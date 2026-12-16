<?php

declare(strict_types=1);

// Pest configuration.
//
// Every test in this suite runs on Integrity\Tests\TestCase, which wraps
// wp-mocks': Brain Monkey's lifecycle, Mockery integration, the WordPress
// stand-ins and the createMockRequest()/createMockApiKeyData() helpers. There
// is no pure-PHP split here as there is in Scrutiny and Trusted, so the whole
// Unit directory is bound. A test file added anywhere under it gets the same
// base class, and with it Brain Monkey — without that, add_action() and the
// rest of the hook layer are simply undefined.
//
// One file stays a PHPUnit class rather than Pest closures:
// Api/RestControllerConstantsTest.php. Its two tests define WP_DEBUG and
// INTEGRITY_ALLOW_INSECURE_TRANSPORT, which cannot be undone once defined, so
// they must run in a separate process — and Pest refuses process isolation
// outright. Pest runs the class as it is.

use Integrity\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit');
