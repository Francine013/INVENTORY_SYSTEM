<?php
$filepath = 'c:/xampp/htdocs/INVENTORY_SYSTEM/functionality.js';
$lines = file($filepath);
$new_lines = [];
$state = 0; // 0=normal, 1=upstream, 2=stash

foreach ($lines as $line) {
    if (strpos($line, '<<<<<<< ') === 0) {
        $state = 1;
    } elseif (strpos($line, '=======') === 0) {
        $state = 2;
    } elseif (strpos($line, '>>>>>>> ') === 0) {
        $state = 0;
    } else {
        if ($state === 0 || $state === 2) {
            $new_lines[] = $line;
        }
    }
}

file_put_contents($filepath, implode("", $new_lines));
echo "Conflicts resolved.";
?>
