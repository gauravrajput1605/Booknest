<?php
require_once __DIR__ . '/../includes/init.php';
require_role('admin');
redirect(url('admin/reports.php'));
