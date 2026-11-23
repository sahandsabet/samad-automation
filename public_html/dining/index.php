<?php
require dirname(__DIR__) . '/../foodapp/bootstrap.php';
redirect(current_user() ? 'dashboard.php' : 'login.php');
