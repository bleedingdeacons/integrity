<?php

declare(strict_types=1);

namespace Integrity;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Integrity\Admin\SettingsPage;
use Integrity\Api\Controllers\GroupController;
use Integrity\Api\Controllers\IntergroupMeetingController;
use Integrity\Api\Controllers\MeetingController;
use Integrity\Api\Controllers\MemberController;
use Integrity\Api\Controllers\PositionController;
use Integrity\Api\RestController;
use Integrity\Api\ValidationDiagnostic;
use Integrity\Auth\ApiKeyManager;
use Integrity\Auth\AuditLogger;
use Integrity\Auth\PreAuthThrottle;
use Integrity\Auth\RateLimiter;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Unity\Core\Interfaces\Container;
use Unity\Groups\Interfaces\GroupFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\Meetings\Interfaces\MeetingFinder;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Positions\Interfaces\PositionFinder;

use function add_action;
use function add_filter;
use function is_admin;

/**
 * Main Plugin Class
 *
 * Follows the same DI pattern as Scrutiny: receives Unity's container,
 * registers Integrity services into it, and resolves them on init.
 */
class Plugin
{
    use \Scribe\HasLogger;

    protected static function logChannel(): string
    {
        return 'integrity';
    }

    private static ?ContainerInterface $container = null;
    private static bool $initialized = false;

    /**
     * Initialize the plugin
     *
     * @param Container $unityContainer The Unity dependency container
     */
    public static function init(Container $unityContainer): void
    {
        if (self::$initialized) {
            return;
        }

        self::$container = $unityContainer;
        self::registerServices($unityContainer);
        self::$initialized = true;
        self::reportMissingFinders($unityContainer);

        // Register REST API routes (must resolve the instance so hooks are registered).
        // Resolved through getContainer() rather than the property because this
        // closure runs later, on rest_api_init — the accessor throws if the
        // plugin was somehow never initialised.
        // Raise core's batch limit. Added here rather than on rest_api_init:
        // WP_REST_Server reads it in its constructor, before that action fires.
        add_filter('rest_get_max_batch_size', [RestController::class, 'raiseBatchLimit']);

        add_action('rest_api_init', function () {
            self::getContainer()->get(RestController::class)->register();
            // Diagnostic only; hooks rest_request_before_callbacks.
            self::getContainer()->get(ValidationDiagnostic::class)->register();
        });

        // Initialize admin
        if (is_admin()) {
            $unityContainer->get(SettingsPage::class)->init();
        }

        // Add security headers
        add_action('rest_api_init', [self::class, 'addSecurityHeaders']);

        self::logDebug('Initialised', ['version' => defined('INTEGRITY_VERSION') ? INTEGRITY_VERSION : 'unknown']);
    }

    /**
     * Say so when a list cannot be answered.
     *
     * The routes stay either way. Until the site is updated the lists answer
     * 500, and so does everything about members, before anything is saved;
     * recording attendance still works.
     */
    private static function reportMissingFinders(Container $container): void
    {
        $missing = array_values(array_filter(
            [GroupFinder::class, MeetingFinder::class, PositionFinder::class, MemberFinder::class, IntergroupMeetingFinder::class],
            static fn (string $finder): bool => !$container->has($finder)
        ));
        if ($missing === []) {
            return;
        }

        self::logError('Integrity: Unity cannot answer lists. Update Unity and TSML for Unity.', ['missing' => $missing]);

        add_action('admin_notices', static function (): void {
            if (current_user_can('manage_options')) {
                echo '<div class="notice notice-error"><p><strong>Integrity:</strong> '
                    . esc_html__('The API cannot list records with the installed versions of Unity and TSML for Unity. Please update both.', 'integrity')
                    . '</p></div>';
            }
        });
    }

    /**
     * Register all Integrity services in Unity's container
     *
     * @param Container $container
     */
    private static function registerServices(Container $container): void
    {
        // ── Auth services ───────────────────────────────────────────────

        $container->register(ApiKeyManager::class, function () {
            return new ApiKeyManager();
        });

        $container->register(AuditLogger::class, function () {
            return new AuditLogger();
        });

        $container->register(RateLimiter::class, function () {
            return new RateLimiter();
        });

        $container->register(PreAuthThrottle::class, function () {
            return new PreAuthThrottle();
        });

        // ── Resource controllers ────────────────────────────────────────

        $container->register(GroupController::class, function (ContainerInterface $c) {
            return new GroupController(
                $c->get(AuditLogger::class)
            );
        });

        $container->register(MeetingController::class, function (ContainerInterface $c) {
            return new MeetingController(
                $c->get(AuditLogger::class)
            );
        });

        $container->register(PositionController::class, function (ContainerInterface $c) {
            return new PositionController(
                $c->get(AuditLogger::class)
            );
        });

        $container->register(MemberController::class, function (ContainerInterface $c) {
            return new MemberController(
                $c->get(AuditLogger::class),
                $c->get(GroupController::class),
                $c->get(PositionController::class),
                $c->get(MeetingController::class)
            );
        });

        $container->register(IntergroupMeetingController::class, function (ContainerInterface $c) {
            return new IntergroupMeetingController(
                $c->get(AuditLogger::class)
            );
        });

        // ── REST Controller (router) ────────────────────────────────────

        $container->register(ValidationDiagnostic::class, function (ContainerInterface $c) {
            return new ValidationDiagnostic($c->get(AuditLogger::class));
        });

        $container->register(RestController::class, function (ContainerInterface $c) {
            return new RestController(
                $c->get(ApiKeyManager::class),
                $c->get(AuditLogger::class),
                $c->get(RateLimiter::class),
                $c->get(PreAuthThrottle::class),
                $c->get(GroupController::class),
                $c->get(MeetingController::class),
                $c->get(PositionController::class),
                $c->get(MemberController::class),
                $c->get(IntergroupMeetingController::class)
            );
        });

        // ── Admin ───────────────────────────────────────────────────────

        $container->register(SettingsPage::class, function (ContainerInterface $c) {
            return new SettingsPage(
                $c->get(ApiKeyManager::class),
                $c->get(AuditLogger::class)
            );
        });
    }

    /**
     * Add security headers to REST API responses
     *
     * Core's /batch/v1 is covered too: the write routes accept batching, and
     * a batch response carries their member records inside a body served
     * under core's route, not ours. Only the outer response reaches this
     * filter, so it is the one place the no-store headers can go.
     */
    public static function addSecurityHeaders(): void
    {
        add_filter('rest_pre_serve_request', function ($served, $result, $request) {
            // WordPress matches routes without regard to case, so this must too.
            $route = strtolower((string) $request->get_route());
            if (strpos($route, '/integrity/') === 0 || $route === '/batch/v1') {
                header('X-Content-Type-Options: nosniff');
                header('X-Frame-Options: DENY');
                header('X-XSS-Protection: 1; mode=block');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('Pragma: no-cache');
            }
            return $served;
        }, 10, 3);
    }

    /**
     * Get the dependency container
     *
     * @return ContainerInterface
     * @throws RuntimeException If plugin is not initialized
     */
    public static function getContainer(): ContainerInterface
    {
        if (self::$container === null) {
            throw new RuntimeException('Integrity Plugin not initialized');
        }
        return self::$container;
    }
}
