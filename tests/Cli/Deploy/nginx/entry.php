<?php

// What PHP received from nginx, for the test to hand to OZone's own Uri on the host.
\header('Content-Type: application/json');

echo \json_encode([
	'file'        => __FILE__,
	'SCRIPT_NAME' => $_SERVER['SCRIPT_NAME'] ?? null,
	'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
	'HTTP_HOST'   => $_SERVER['HTTP_HOST'] ?? null,
]);
