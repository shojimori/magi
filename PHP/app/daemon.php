<?php

require_once __DIR__ . '/Daemon.php';

$daemon = new Daemon();
exit($daemon->run());
