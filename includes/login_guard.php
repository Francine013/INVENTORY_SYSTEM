<?php

/**
 * Login attempt tracking / lockout
 * ------------------------------------------------------------------
 * Every staff account (ADMIN, CASHIER, INVENTORY_STAFF) signs in through
 * login.php and shares this one code path. Every role gets the same 3-attempt
 * budget: each wrong password spends one attempt, and a correct password before
 * the budget runs out logs the user in and restores all 3 attempts. What
 * happens on the 3rd consecutive failure depends on the role:
 *
 *   ADMIN              locked for LOGIN_LOCK_MINUTES (15) minutes, then the
 *                      account unlocks itself and the counter goes back to 3.
 *   CASHIER            locked until an ADMIN resets the account in User
 *   INVENTORY_STAFF    Management — the lockout never expires on its own.
 *
 * Every attempt — successful or not — is written to system_audit_logs so it
 * shows up in the Audit Trail report with the user, date/time and result.
 *
 * Reuses the existing `users`.Login_Attempts` counter (3 = full, 0 = spent) and
 * adds two columns:
 *   Login_Locked_Until  DATETIME  expiry of a *temporary* lock; set only for
 *                                the roles in LOGIN_TEMPORARY_LOCK_ROLES
 *   Last_Failed_Login   DATETIME  timestamp of the last failed attempt
 *
 * Every helper here is fail-safe: a schema or write error must never stop a
 * legitimate user from logging in, so problems are swallowed and the login flow
 * falls back to the previous behaviour.
 */

/** Consecutive failed attempts allowed before the account is locked. */
if (!defined('LOGIN_MAX_ATTEMPTS')) {
    define('LOGIN_MAX_ATTEMPTS', 3);
}

/** How long a temporary lockout lasts before the account frees itself. */
if (!defined('LOGIN_LOCK_MINUTES')) {
    define('LOGIN_LOCK_MINUTES', 15);
}

/**
 * Roles whose lockout expires on its own after LOGIN_LOCK_MINUTES. Any role not
 * listed here stays locked until an admin resets it, which is why the value is
 * an explicit list rather than a default of "everyone".
 */
if (!defined('LOGIN_TEMPORARY_LOCK_ROLES')) {
    define('LOGIN_TEMPORARY_LOCK_ROLES', 'ADMIN');
}


/**
 * Whether this role's lockout lifts itself after LOGIN_LOCK_MINUTES (true) or
 * waits for an admin reset (false). Case and spacing are ignored so the value
 * can be edited without worrying about formatting.
 */
function login_guard_role_uses_temporary_lock(?string $role): bool
{
    $role = strtoupper(trim((string) $role));
    if ($role === '') {
        return false;
    }

    $temporary = array_map(
        static function (string $value): string {
            return strtoupper(trim($value));
        },
        explode(',', (string) LOGIN_TEMPORARY_LOCK_ROLES)
    );

    return in_array($role, $temporary, true);
}


/**
 * Ensure the login-attempt columns exist and that every row has a sane counter.
 *
 * Idempotent and never throws. Mirrors the ensure*() helpers in config.php:
 * information_schema is used instead of ADD COLUMN IF NOT EXISTS, which silently
 * does nothing on MySQL < 8.
 */
function login_guard_ensure_schema(PDO $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $has = static function (string $column) use ($conn): bool {
            $stmt = $conn->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME   = 'users'
                   AND COLUMN_NAME  = ?"
            );
            $stmt->execute([$column]);
            return ((int) $stmt->fetchColumn()) > 0;
        };

        if (!$has('Login_Locked_Until')) {
            $conn->exec("ALTER TABLE `users` ADD COLUMN `Login_Locked_Until` DATETIME NULL DEFAULT NULL");
        }
        if (!$has('Last_Failed_Login')) {
            $conn->exec("ALTER TABLE `users` ADD COLUMN `Last_Failed_Login` DATETIME NULL DEFAULT NULL");
        }

        // Legacy rows: Login_Attempts was NULL or already spent by the old
        // permanent lock. Both mean "no active lock", so refill the counter —
        // otherwise a recovered account could never accumulate attempts again.
        $conn->exec("UPDATE `users`
                        SET Login_Attempts = " . (int) LOGIN_MAX_ATTEMPTS . "
                      WHERE Login_Attempts IS NULL OR Login_Attempts < 0");
    } catch (Exception $e) {
        // Silently fail — the login flow must never break on a schema hiccup.
    }
}


/**
 * Read the lockout state for a username and lift an expired lock on the way.
 *
 * Lifting here (rather than in a cron/sweep) keeps the behaviour correct with
 * no background job: the first request made after the 15 minutes are up simply
 * sees a clean counter and is allowed through without consuming an attempt.
 *
 * @return array{
 *     user_id:int, exists:bool, role:string, status:string,
 *     attempts_remaining:int, locked:bool, locked_until:?string,
 *     seconds_remaining:int
 * }
 */
function login_guard_account_state(PDO $conn, string $username): array
{
    $state = [
        'user_id'            => 0,
        'exists'             => false,
        'role'               => '',
        'status'             => '',
        'attempts_remaining' => (int) LOGIN_MAX_ATTEMPTS,
        'locked'             => false,
        'locked_until'       => null,
        'seconds_remaining'  => 0,
        'temporary_lock'     => false,
    ];

    $username = trim($username);
    if ($username === '') {
        return $state;
    }

    try {
        login_guard_ensure_schema($conn);

        $stmt = $conn->prepare("
            SELECT User_ID, Role, Status, Login_Attempts, Login_Locked_Until
            FROM users
            WHERE Username = ?
            LIMIT 1
        ");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $state;
        }

        $state['user_id']    = (int) $row['User_ID'];
        $state['exists']     = true;
        $state['role']       = (string) $row['Role'];
        $state['status']     = (string) $row['Status'];
        $state['attempts_remaining'] = max(0, (int) $row['Login_Attempts']);
        $state['locked_until'] = !empty($row['Login_Locked_Until']) ? (string) $row['Login_Locked_Until'] : null;
        $state['temporary_lock'] = login_guard_role_uses_temporary_lock($state['role']);

        if ($state['attempts_remaining'] > 0) {
            // Budget left: never locked, whatever stamp the row may still carry.
            $state['locked']        = false;
            $state['seconds_remaining'] = 0;
        } elseif (!$state['temporary_lock']) {
            // Cashier / inventory staff: a spent counter is a lock that only an
            // admin reset clears. No expiry, no countdown, and an old or
            // unparsable stamp is deliberately ignored so the lock cannot be
            // lifted by time alone.
            $state['locked']             = true;
            $state['locked_until']       = null;
            $state['seconds_remaining']  = 0;
        } elseif ($state['locked_until'] !== null) {
            // Admin with a temporary lock: honour it until the 15 minutes are up,
            // then unlock the account and hand back a full counter. An
            // unreadable stamp counts as expired so a bad value can never lock
            // an admin out forever.
            $lockTs    = strtotime($state['locked_until']);
            $remaining = $lockTs ? ($lockTs - time()) : 0;

            if ($remaining > 0) {
                $state['locked']            = true;
                $state['seconds_remaining'] = $remaining;
            } else {
                $conn->prepare("
                    UPDATE users
                       SET Login_Attempts = ?, Login_Locked_Until = NULL
                     WHERE User_ID = ? AND Login_Locked_Until IS NOT NULL
                ")->execute([(int) LOGIN_MAX_ATTEMPTS, $state['user_id']]);

                $state['locked']             = false;
                $state['locked_until']       = null;
                $state['seconds_remaining']  = 0;
                $state['attempts_remaining'] = (int) LOGIN_MAX_ATTEMPTS;
            }
        } else {
            // Admin whose counter ran out without a stamp (legacy row, or a
            // cleared stamp): start the temporary window now instead of
            // leaving the account in limbo.
            $conn->prepare("
                UPDATE users
                   SET Login_Locked_Until = DATE_ADD(NOW(), INTERVAL " . (int) LOGIN_LOCK_MINUTES . " MINUTE)
                 WHERE User_ID = ? AND Login_Locked_Until IS NULL
            ")->execute([$state['user_id']]);

            $state['locked']            = true;
            $state['seconds_remaining'] = (int) LOGIN_LOCK_MINUTES * 60;
            $state['locked_until']      = date('Y-m-d H:i:s', time() + (int) LOGIN_LOCK_MINUTES * 60);
        }
    } catch (Exception $e) {
        // Unreadable state must never lock anyone out — report "no lock" and
        // let the caller fall through to the normal password check.
        $state['locked']             = false;
        $state['locked_until']       = null;
        $state['seconds_remaining']  = 0;
        $state['attempts_remaining'] = (int) LOGIN_MAX_ATTEMPTS;
        return $state;
    }

    return $state;
}


/**
 * Count one failed login and lock the account once the attempts run out.
 *
 * Two conditional writes, in order: the counter is decremented (GREATEST() so it
 * can never go below zero), then the lock is armed from the *stored* counter
 * rather than from a state read — reading in between could refill a spent
 * counter before the lock is written. Both writes are idempotent, so repeated
 * submissions while locked cannot extend the window or drive the counter
 * negative.
 *
 * A spent counter locks the account either way; only the expiry stamp differs.
 * Admin accounts get LOGIN_LOCK_MINUTES stamped on the row so the lock lifts
 * itself, while cashier / inventory staff get no stamp and stay locked until
 * someone resets them in User Management.
 *
 * @return array The refreshed state (see login_guard_account_state()).
 */
function login_guard_register_failure(PDO $conn, int $userId, string $username): array
{
    // The role decides whether the lock expires, so it is read before the
    // counter is touched. A failed read is treated as "no expiry", which is the
    // safe direction: the account still locks, it just needs an admin reset.
    $role = null;
    try {
        $stmt = $conn->prepare("SELECT Role FROM users WHERE User_ID = ? LIMIT 1");
        $stmt->execute([$userId]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $role = (string) $found['Role'];
        }
    } catch (Exception $e) {
        $role = null;
    }

    try {
        login_guard_ensure_schema($conn);

        $conn->prepare("
            UPDATE users
               SET Login_Attempts     = GREATEST(Login_Attempts - 1, 0),
                   Last_Failed_Login  = NOW()
             WHERE User_ID = ? AND Login_Attempts > 0
        ")->execute([$userId]);

        if (login_guard_role_uses_temporary_lock($role)) {
            $conn->prepare("
                UPDATE users
                   SET Login_Attempts     = 0,
                       Login_Locked_Until = DATE_ADD(NOW(), INTERVAL " . (int) LOGIN_LOCK_MINUTES . " MINUTE)
                 WHERE User_ID = ? AND Login_Attempts <= 0 AND Login_Locked_Until IS NULL
            ")->execute([$userId]);
        } else {
            // Staff lockout: pin the counter at 0 and make sure no stale stamp
            // can turn this into a self-expiring lock.
            $conn->prepare("
                UPDATE users
                   SET Login_Attempts = 0, Login_Locked_Until = NULL
                 WHERE User_ID = ? AND Login_Attempts <= 0
            ")->execute([$userId]);
        }
    } catch (Exception $e) {
        // Never block a login because the counter could not be written.
    }

    return login_guard_account_state($conn, $username);
}


/**
 * Clear the failed-attempt counter and any lock. Called on a successful login
 * and after a password reset, so a user who locked themselves out can always
 * get back in.
 *
 * Last_Failed_Login is deliberately left in place: it records when the last
 * failure happened, not whether a failure is still outstanding.
 */
function login_guard_reset(PDO $conn, int $userId): void
{
    try {
        login_guard_ensure_schema($conn);

        $conn->prepare("
            UPDATE users
               SET Login_Attempts     = ?,
                   Login_Locked_Until = NULL
             WHERE User_ID = ?
        ")->execute([(int) LOGIN_MAX_ATTEMPTS, $userId]);
    } catch (Exception $e) {
        // Nothing to do — the next successful login will try again.
    }
}


/**
 * Write a login attempt to the audit trail.
 *
 * The action is the result, User_ID is the account, and Log_Date is the
 * date/time — the three columns the Audit Trail report already renders. An
 * unknown username has no row to point at, so it is stored under User_ID 0 with
 * the attempted name kept in the description (the report falls back to
 * "User #0" plus that description).
 *
 * Never throws: losing a log line must not break the login.
 */
function login_guard_log(PDO $conn, ?int $userId, string $username, string $action, string $description): void
{
    try {
        $username = trim($username);
        if ($username !== '') {
            $description .= ' (username: ' . $username . ')';
        }

        $conn->prepare("
            INSERT INTO system_audit_logs (User_ID, Action, Description)
            VALUES (?, ?, ?)
        ")->execute([
            $userId !== null && $userId > 0 ? $userId : 0,
            $action,
            $description,
        ]);
    } catch (Exception $e) {
        // Auditing is best-effort here.
    }
}


/**
 * "14:32" style clock time a *temporary* lock lifts, in the app timezone. Empty
 * for staff accounts, which have no expiry at all.
 */
function login_guard_unlock_time(array $state): string
{
    if (empty($state['locked_until'])) {
        return '';
    }
    $ts = strtotime((string) $state['locked_until']);
    return $ts ? date('g:i A', $ts) : '';
}


/**
 * Whether this lock is one that lifts itself (admin) or one that waits for an
 * admin reset (cashier / inventory staff).
 */
function login_guard_is_temporary(array $state): bool
{
    if (array_key_exists('temporary_lock', $state)) {
        return !empty($state['temporary_lock']);
    }
    return login_guard_role_uses_temporary_lock($state['role'] ?? null);
}


/**
 * Message shown when a login is refused because the account is locked. Admin
 * accounts get the countdown wording because their lock really does expire;
 * staff get the "contact an administrator" wording, because nothing but an
 * admin reset will let them back in.
 */
function login_guard_lock_message(array $state): string
{
    $attempts = (int) LOGIN_MAX_ATTEMPTS;

    if (!login_guard_is_temporary($state)) {
        return 'Account locked after ' . $attempts
             . ' consecutive failed login attempts. Please contact an administrator '
             . 'to have your account unlocked in User Management.';
    }

    $minutes = (int) ceil(max(0, (int) $state['seconds_remaining']) / 60);
    $minutes = max(1, $minutes);
    $unlock  = login_guard_unlock_time($state);

    $msg = 'Account temporarily locked after ' . $attempts
         . ' consecutive failed login attempts. Please try again in ' . $minutes . ' minute'
         . ($minutes === 1 ? '' : 's') . '.';
    if ($unlock !== '') {
        $msg .= ' (Available at ' . $unlock . ')';
    }
    return $msg;
}


/**
 * The "attempts remaining" / lockout sentence for a failed login. The count is
 * read from the stored counter, never hardcoded, so it always matches what the
 * next wrong password will cost.
 */
function login_guard_attempts_note(array $state): string
{
    $remaining = max(0, (int) $state['attempts_remaining']);

    // No attempts left is a lockout whether or not an expiry stamp exists, so
    // the user is never told to "try again" pointlessly.
    if (!empty($state['locked']) || $remaining < 1) {
        return login_guard_lock_message($state);
    }

    $lockout = login_guard_is_temporary($state)
        ? 'before the account is locked for ' . (int) LOGIN_LOCK_MINUTES . ' minutes'
        : 'before the account is locked';

    return 'Attempts remaining: ' . $remaining
         . ' of ' . (int) LOGIN_MAX_ATTEMPTS
         . ' ' . $lockout . '.';
}


/**
 * Message shown after a wrong password, stating how many attempts are left
 * before the account locks.
 */
function login_guard_failure_message(array $state, string $reason = 'Wrong password'): string
{
    $message = rtrim($reason, '!') . '!';
    $note    = login_guard_attempts_note($state);

    return $note === '' ? $message : $message . ' ' . $note;
}


/**
 * One-line audit description of a lock, worded for the role so the Audit Trail
 * never claims a staff account will unlock itself.
 */
function login_guard_lock_summary(array $state): string
{
    $attempts = (int) LOGIN_MAX_ATTEMPTS;

    if (!login_guard_is_temporary($state)) {
        return 'Account locked after ' . $attempts
             . ' consecutive failed attempts. Stays locked until an administrator '
             . 'resets the account in User Management.';
    }

    $unlock = login_guard_unlock_time($state);

    return 'Account temporarily locked for ' . (int) LOGIN_LOCK_MINUTES
         . ' minutes after ' . $attempts . ' consecutive failed attempts. Unlock at '
         . ($unlock !== '' ? $unlock : 'n/a') . '.';
}
