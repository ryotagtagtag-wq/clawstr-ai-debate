<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use PHPUnit\Framework\TestCase;

abstract class BaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        if (!defined('TESTS_APP_INIT')) {
            define('TESTS_APP_INIT', '1');
            try {
                App::init(__DIR__.'/..');
            } catch (\Throwable $e) {
                // App may already be initialized or storage issues; ignore for tests
            }
        }
    }
}
