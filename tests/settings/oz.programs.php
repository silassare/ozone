<?php

/**
 * Copyright (c) 2017-present, Emile Silas Sare
 *
 * This file is part of OZone package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

/*
 * One program, read by {@see \OZONE\Tests\Programs\ProgramTest}. Spawned, so a plan that writes a
 * unit per long-lived program writes none for it.
 */
return [
	'OZ_PROGRAMS' => [
		'answer' => ['command' => [PHP_BINARY, \dirname(__DIR__) . '/Support/answer_program.php'], 'timeout' => 5],
	],
];
