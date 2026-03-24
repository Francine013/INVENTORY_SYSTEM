<?php
$pw = 'staff101';
$hash = '$2y$10$EfqkoiGrHkNEVfvwF.wxYeYxWHU/qaqEsny9aQRqJq5P3EkaPKNWC';

if (password_verify($pw, $hash)) {
    echo "✅ Hash matches!";
} else {
    echo "❌ Hash does NOT match!";
}
?>
