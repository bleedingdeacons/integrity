<?php

declare(strict_types=1);

namespace Integrity\Api;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Integrity\Api\Controllers\GroupController;
use Integrity\Api\Controllers\IntergroupMeetingController;
use Integrity\Api\Controllers\MeetingController;
use Integrity\Api\Controllers\MemberController;
use Integrity\Api\Controllers\PositionController;
use Integrity\Auth\ApiKeyManager;
use Integrity\Auth\PreAuthThrottle;
use Integrity\Auth\RateLimiter;
use Integrity\Auth\AuditLogger;
use Scribe\HasLogger;
use Warden\OncePerRequest;
use Warden\PresentedKey;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * REST API Controller
 *
 * Thin routing layer that handles authentication, rate limiting, and audit
 * logging, then delegates request handling to resource-specific controllers.
 *
 * Dependencies are injected via constructor following the Scrutiny DI pattern.
 *
 * Resource controllers:
 * - GroupController              → /groups
 * - MeetingController            → /meetings
 * - PositionController           → /positions
 * - MemberController             → /members
 * - IntergroupMeetingController  → /intergroup-meetings
 */
class RestController
{
    use HasLogger;

    private const REST_NAMESPACE = 'integrity/v1';

    /** The permission that grants every scope. */
    private const ALL_PERMISSIONS = '*';

    /**
     * The scope each `expand` value reaches, keyed by the value itself.
     *
     * An allow-list rather than a naming convention: an expansion whose name
     * does not map to a scope contributes no requirement, so adding one here
     * is what grants it reach. A new expansion that forgets this entry is
     * simply unauthorised by its own name, never silently free.
     */
    private const EXPANSION_SCOPES = [
        'meetings' => 'meetings:read',
    ];

    /**
     * Opt-in for WordPress core's batch endpoint (`POST /wp-json/batch/v1`).
     *
     * Core only lets POST, PUT, PATCH and DELETE into a batch, so this is set
     * on the write routes alone. Reads stay on their own paginated endpoints.
     */
    private const ALLOW_BATCH = ['v1' => true];

    /** Core's batch route, as WP_REST_Request::get_route() reports it. */
    private const BATCH_ROUTE = '/batch/v1';

    /**
     * Requests allowed in one batch, raised from core's default of 25.
     *
     * Cheap to allow because the key is validated once per batch (see
     * validateKeyForRequest()); every sub-request still counts against the
     * key's rate limit, so a batch cannot spend more than the key could
     * spend one request at a time.
     */
    public const MAX_BATCH_SIZE = 256;

    private ApiKeyManager $apiKeyManager;
    private AuditLogger $auditLogger;

    /**
     * The outer `/batch/v1` request while one is being served, else null.
     *
     * Core builds each sub-request from the batch body alone, so the HTTP
     * headers the client actually sent — Authorization among them — never
     * reach the sub-request. Holding the outer request lets checkPermission()
     * fall back to its credentials. See extractApiKey().
     */
    private ?WP_REST_Request $batchRequest = null;

    /**
     * validateKey() results for the batch in progress, keyed by key hash.
     *
     * validateKey() is a fixed eight Argon2id verifies at 64 MiB each. Without
     * this a 25-item batch would run two hundred of them for one credential.
     * Cleared when the batch ends, so nothing outlives the request that
     * proved it.
     *
     * @var array<string, array<string, mixed>|false>
     */
    private array $batchKeyCache = [];
    private RateLimiter $rateLimiter;
    private PreAuthThrottle $preAuthThrottle;

    // Resource controllers
    private GroupController $groupController;
    private MeetingController $meetingController;
    private PositionController $positionController;
    private MemberController $memberController;
    private IntergroupMeetingController $intergroupMeetingController;

    /**
     * The currently registered rest_post_dispatch filter callback.
     *
     * Stored so it can be removed after each request, preventing closure
     * accumulation when WordPress handles multiple REST calls in one process.
     *
     * @var callable|null
     */
    private $rateLimitFilter = null;

    /**
     * judge(), once per request: Warden's OncePerRequest.
     *
     * WordPress calls a route's permission_callback more than once per
     * request. respond_to_request() calls it to decide whether to dispatch,
     * and then rest_send_allow_header(), on rest_post_dispatch, calls it
     * again for every handler on the matched route to work out the Allow
     * header — passing the same request object. Before integrity#90, every
     * request was judged twice: two validateKey() runs (sixteen Argon2id
     * verifies), two rate-limit increments, two audit rows, and on a refusal
     * two pre-authentication penalties.
     *
     * OncePerRequest keys each verdict by the request object in a WeakMap,
     * so the second call gets the first call's answer and none of its side
     * effects. Batch sub-requests are separate objects and are still judged
     * one by one, with the key itself cached per batch as before — see
     * validateKeyForRequest().
     */
    private OncePerRequest $permission;

    public function __construct(
        ApiKeyManager $apiKeyManager,
        AuditLogger $auditLogger,
        RateLimiter $rateLimiter,
        PreAuthThrottle $preAuthThrottle,
        GroupController $groupController,
        MeetingController $meetingController,
        PositionController $positionController,
        MemberController $memberController,
        IntergroupMeetingController $intergroupMeetingController
    ) {
        $this->permission = new OncePerRequest(fn (WP_REST_Request $request): bool|WP_Error => $this->judge($request));
        $this->apiKeyManager = $apiKeyManager;
        $this->auditLogger = $auditLogger;
        $this->rateLimiter = $rateLimiter;
        $this->preAuthThrottle = $preAuthThrottle;
        $this->groupController = $groupController;
        $this->meetingController = $meetingController;
        $this->positionController = $positionController;
        $this->memberController = $memberController;
        $this->intergroupMeetingController = $intergroupMeetingController;
    }

    // ── Route Registration ──────────────────────────────────────────────

    /**
     * Register REST API routes.
     *
     * Each route delegates to the appropriate resource controller for
     * argument definitions and request handling.
     */
    public function register(): void
    {
        $this->registerGroupRoutes();
        $this->registerMeetingRoutes();
        $this->registerPositionRoutes();
        $this->registerMemberRoutes();
        $this->registerIntergroupMeetingRoutes();
        $this->registerHealthRoute();

        // Bracket core's batch handler. Both filters run inside
        // respond_to_request(), which serve_request() and rest_do_request()
        // share, so the window opens and closes on either path. Sub-requests
        // pass through the same filters with their own routes and are ignored.
        add_filter('rest_request_before_callbacks', [$this, 'beginBatch'], 10, 3);
        add_filter('rest_request_after_callbacks', [$this, 'endBatch'], 10, 3);
    }

    // ── Batch Requests ──────────────────────────────────────────────────

    /**
     * Raise core's batch limit to MAX_BATCH_SIZE.
     *
     * The filter is site-wide — core has one batch limit for every route — so
     * this only ever raises it: a site, or another plugin, that already allows
     * more keeps its own figure.
     *
     * Hooked from Plugin::init(), not register(): core reads the limit in
     * WP_REST_Server's constructor, which runs before rest_api_init fires, so
     * a filter added from a rest_api_init callback would never be consulted.
     *
     * @param mixed $size The limit so far
     */
    public static function raiseBatchLimit($size): int
    {
        return max((int) $size, self::MAX_BATCH_SIZE);
    }

    /**
     * Record the outer request when core starts serving `/batch/v1`.
     *
     * @param mixed $response Passed through unchanged
     * @param mixed $handler
     * @param mixed $request
     * @return mixed
     */
    public function beginBatch($response, $handler = null, $request = null)
    {
        if ($request instanceof WP_REST_Request && $request->get_route() === self::BATCH_ROUTE) {
            $this->batchRequest = $request;
            $this->batchKeyCache = [];
        }

        return $response;
    }

    /**
     * Forget the outer request and its cached key once the batch is served.
     *
     * @param mixed $response Passed through unchanged
     * @param mixed $handler
     * @param mixed $request
     * @return mixed
     */
    public function endBatch($response, $handler = null, $request = null)
    {
        if ($request instanceof WP_REST_Request && $request->get_route() === self::BATCH_ROUTE) {
            $this->batchRequest = null;
            $this->batchKeyCache = [];
        }

        return $response;
    }

    /**
     * Validate a key, once per batch.
     *
     * Outside a batch this is validateKey() and nothing more. Inside one, the
     * first sub-request pays for the verify and the rest reuse its answer —
     * a rejection included, so a batch of bad keys costs one verify too.
     *
     * @return array{0: array<string, mixed>|null, 1: bool} Key data or null, and whether it came from the cache
     */
    private function validateKeyForRequest(string $apiKey, ?string $clientIp): array
    {
        if ($this->batchRequest === null) {
            return [$this->apiKeyManager->validateKey($apiKey, $clientIp), false];
        }

        $cacheKey = hash('sha256', $apiKey);
        if (array_key_exists($cacheKey, $this->batchKeyCache)) {
            $cached = $this->batchKeyCache[$cacheKey];
            return [$cached === false ? null : $cached, true];
        }

        $keyData = $this->apiKeyManager->validateKey($apiKey, $clientIp);
        $this->batchKeyCache[$cacheKey] = $keyData ?? false;

        return [$keyData, false];
    }

    private function registerGroupRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/groups', [
            'methods' => 'GET',
            'callback' => [$this->groupController, 'getGroups'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->groupController->getGroupsArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/groups/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->groupController, 'getGroup'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    },
                ],
                'expand' => [
                    'default' => '',
                    'validate_callback' => function ($param) {
                        $allowed = ['meetings'];
                        $requested = array_filter(array_map('trim', explode(',', $param)));
                        return empty(array_diff($requested, $allowed));
                    },
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);
    }

    private function registerMeetingRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/meetings', [
            'methods' => 'GET',
            'callback' => [$this->meetingController, 'getMeetings'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->meetingController->getMeetingsArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/meetings/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->meetingController, 'getMeeting'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    },
                ],
            ],
        ]);
    }

    private function registerPositionRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/positions', [
            'methods' => 'GET',
            'callback' => [$this->positionController, 'getPositions'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->positionController->getPositionsArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/positions/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->positionController, 'getPosition'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    },
                ],
            ],
        ]);
    }

    private function registerMemberRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/members', [
            'methods' => 'GET',
            'callback' => [$this->memberController, 'getMembers'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->memberController->getMembersArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/members/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->memberController, 'getMember'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    },
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/members/(?P<id>\d+)/update', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->memberController, 'updateMember'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->memberController->getUpdateMemberArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/members/create', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->memberController, 'createMember'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->memberController->getCreateMemberArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/members/(?P<id>\d+)/compliance', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->memberController, 'recordCompliance'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->memberController->getRecordComplianceArgs(),
        ]);
    }

    private function registerIntergroupMeetingRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings', [
            'methods' => 'GET',
            'callback' => [$this->intergroupMeetingController, 'getIntergroupMeetings'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->intergroupMeetingController->getIntergroupMeetingsArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this->intergroupMeetingController, 'getIntergroupMeeting'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    },
                ],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings/(?P<id>\d+)/register-group', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->intergroupMeetingController, 'registerIntergroupMeetingAttendee'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->intergroupMeetingController->getRegisterAttendeeArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings/(?P<id>\d+)/unregister-group', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->intergroupMeetingController, 'unregisterIntergroupMeetingAttendee'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->intergroupMeetingController->getUnregisterAttendeeArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings/(?P<id>\d+)/register-officer', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->intergroupMeetingController, 'registerIntergroupMeetingOfficer'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->intergroupMeetingController->getRegisterOfficerArgs(),
        ]);

        register_rest_route(self::REST_NAMESPACE, '/intergroup-meetings/(?P<id>\d+)/unregister-officer', [
            'methods' => 'POST',
            'allow_batch' => self::ALLOW_BATCH,
            'callback' => [$this->intergroupMeetingController, 'unregisterIntergroupMeetingOfficer'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => $this->intergroupMeetingController->getUnregisterOfficerArgs(),
        ]);
    }

    private function registerHealthRoute(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/health', [
            'methods' => 'GET',
            'callback' => [$this, 'healthCheck'],
            'permission_callback' => '__return_true',
        ]);
    }

    // ── Authentication & Rate Limiting ──────────────────────────────────

    /**
     * Check permission and authenticate request.
     *
     * This is the single permission_callback for all authenticated routes.
     * It validates the API key, enforces rate limits, checks endpoint-level
     * permissions, and stores request context for use by controllers.
     *
     * Judges each request once, however many times WordPress asks; see
     * $permission.
     *
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function checkPermission(WP_REST_Request $request)
    {
        return ($this->permission)($request);
    }

    /**
     * The work behind checkPermission(), run once per request.
     */
    private function judge(WP_REST_Request $request): bool|WP_Error
    {
        $startTime = microtime(true);

        // Base context attached to every auth log line for this request.
        $route     = $request->get_route();
        $method    = $request->get_method();
        $clientIp  = $this->auditLogger->getClientIp();
        $userAgent = $request->get_header('User-Agent');

        $baseContext = [
            'route'      => $route,
            'method'     => $method,
            'client_ip'  => $clientIp,
            'user_agent' => $userAgent,
            'headers'    => $this->collectRequestHeaders($request),
        ];

        self::logDebug('Auth check started', $baseContext);

        // Refuse a client that has already spent its pre-authentication
        // budget. This sits ahead of every other rejection path on purpose.
        //
        // The per-key RateLimiter further down cannot cover any of them: it
        // keys on an id that only a *successful* validation produces, so
        // until this existed a caller with no credential had no limit at
        // all. Two costs were unbounded as a result — validateKey() runs a
        // deliberately fixed eight Argon2id verifies at 64 MiB each, and
        // every rejection writes a row to the audit table.
        //
        // Placing the check first bounds both, for a bad key, a missing key
        // and a plain-HTTP request alike. Nothing is logged to the audit
        // table on this path: continuing to write a row per refusal would
        // leave the table fillable even once the CPU cost is capped. The
        // attempts that established the block are all logged below.
        if ($this->preAuthThrottle->isBlocked($clientIp)) {
            $retryAfter = $this->preAuthThrottle->retryAfter();
            self::logNotice('Auth rejected: pre-authentication attempt limit exceeded', $baseContext + [
                    'retry_after' => $retryAfter,
                ]);
            $this->attachRetryAfterFilter($retryAfter);

            return new WP_Error(
                'too_many_attempts',
                'Too many failed authentication attempts. Try again later.',
                ['status' => 429]
            );
        }

        // Require HTTPS in production. The escape hatch is a dedicated
        // constant, deliberately not WP_DEBUG — see allowsInsecureTransport().
        if (get_option('integrity_require_https', true) && !is_ssl() && !self::allowsInsecureTransport()) {
            $this->preAuthThrottle->penalise($clientIp);
            self::logWarning('Auth rejected: HTTPS required but request was not secure', $baseContext);
            $this->logFailedRequest($request, 403, $startTime);
            return new WP_Error(
                'https_required',
                'HTTPS is required for API access',
                ['status' => 403]
            );
        }

        // Get API key from header
        $apiKey = $this->extractApiKey($request);

        if (!$apiKey) {
            self::logWarning('Auth rejected: no API key in Authorization or X-API-Key header', $baseContext + [
                    'has_authorization_header' => $request->get_header('Authorization') !== null,
                    'has_x_api_key_header'     => $request->get_header('X-API-Key') !== null,
                ]);
            $this->preAuthThrottle->penalise($clientIp);
            $this->logFailedRequest($request, 401, $startTime);
            return new WP_Error(
                'missing_api_key',
                'API key is required. Provide it in the Authorization header as: Bearer <api_key>',
                ['status' => 401]
            );
        }

        // Fingerprint the key for logging — never log the raw secret.
        $keyFingerprint = substr(hash('sha256', $apiKey), 0, 8);
        $baseContext['key_fingerprint'] = $keyFingerprint;

        self::logDebug('API key extracted, validating', $baseContext);

        // Validate API key (once per batch — see validateKeyForRequest())
        [$keyData, $fromBatchCache] = $this->validateKeyForRequest($apiKey, $clientIp);
        if ($this->batchRequest !== null) {
            $baseContext['batch'] = true;
        }

        if (!$keyData) {
            // Charge the failure before returning, so a caller working
            // through candidate keys exhausts the budget rather than the
            // server's CPU. A cached rejection inside a batch cost nothing
            // to produce, so it is charged once, not once per sub-request.
            if (!$fromBatchCache) {
                $this->preAuthThrottle->penalise($clientIp);
            }
            self::logWarning('Auth rejected: API key invalid, expired, or IP not allowlisted', $baseContext);
            $this->logFailedRequest($request, 401, $startTime);
            return new WP_Error(
                'invalid_api_key',
                'Invalid or expired API key',
                ['status' => 401]
            );
        }

        // Check rate limits (cast to int as database returns strings)
        $apiKeyId  = (int) $keyData['id'];
        $rateLimit = (int) $keyData['rate_limit'];

        $baseContext['api_key_id'] = $apiKeyId;
        self::logDebug('API key validated, checking rate limit', $baseContext + [
                'rate_limit' => $rateLimit,
            ]);

        $rateLimitResult = $this->rateLimiter->checkAndIncrement($apiKeyId, $rateLimit);

        if (!$rateLimitResult['allowed']) {
            self::logNotice('Auth rejected: rate limit exceeded', $baseContext + [
                    'rate_limit' => $rateLimit,
                    'remaining'  => $rateLimitResult['remaining'] ?? 0,
                    'reset'      => $rateLimitResult['reset'] ?? null,
                ]);
            $this->logFailedRequest($request, 429, $startTime, $apiKeyId);

            $response = new WP_Error(
                'rate_limit_exceeded',
                'Rate limit exceeded. Try again later.',
                ['status' => 429]
            );

            // Add rate limit headers
            $this->attachRateLimitFilter($rateLimit, $rateLimitResult);

            return $response;
        }

        // Check endpoint-specific permissions. Every scope the request
        // actually reaches, not just the one its path implies — see
        // expansionPermissions().
        $requiredPermissions = array_merge(
            [$this->getRequiredPermission($route)],
            $this->expansionPermissions($request)
        );

        foreach ($requiredPermissions as $requiredPermission) {
            if (
                in_array($requiredPermission, $keyData['permissions'], true)
                || in_array(self::ALL_PERMISSIONS, $keyData['permissions'], true)
            ) {
                continue;
            }

            self::logWarning('Auth rejected: insufficient permissions for endpoint', $baseContext + [
                    'required_permission' => $requiredPermission,
                    'granted_permissions' => $keyData['permissions'],
                ]);
            $this->logFailedRequest($request, 403, $startTime, $apiKeyId);
            return new WP_Error(
                'insufficient_permissions',
                "This API key does not have permission to access: {$requiredPermission}",
                ['status' => 403]
            );
        }

        $requiredPermission = $requiredPermissions[0];

        // Store key data for use in controller callbacks (cast id to int for type safety)
        $keyData['api_key_id'] = $apiKeyId;
        $request->set_param('_integrity_key_data', $keyData);
        $request->set_param('_integrity_start_time', $startTime);
        $request->set_param('_integrity_rate_limit', $rateLimitResult);

        // Add rate limit headers to successful responses
        $this->attachRateLimitFilter($rateLimit, $rateLimitResult);

        self::logInfo('Auth succeeded', $baseContext + [
                'required_permission' => $requiredPermission,
                'rate_limit_remaining' => $rateLimitResult['remaining'] ?? null,
                'duration_ms'          => (int) round((microtime(true) - $startTime) * 1000),
            ]);

        return true;
    }

    /**
     * Whether this install permits API traffic over plain HTTP.
     *
     * <b>Why this is a constant of its own.</b> The condition here used to be
     * `defined('WP_DEBUG') && WP_DEBUG`, which meant a debugging flag switched
     * off a transport-security control. WP_DEBUG is routinely left on for a
     * staging site and not rarely on a live one while something is being
     * chased, and on any such install API keys travelled over plain HTTP with
     * nothing in the admin saying so. The keys are long-lived and
     * permission-bearing, so that is not a debugging concern.
     *
     * INTEGRITY_ALLOW_INSECURE_TRANSPORT makes weakening the control a
     * deliberate edit to wp-config.php rather than a side effect of turning
     * debugging on. It exists to be set on a laptop and nowhere else. Reach
     * and Fellowship carry the same constant for the same reason.
     *
     * <b>Why not the admin setting.</b> `integrity_require_https` already
     * turns the check off from the settings screen, and that stays the
     * supported way for an administrator to make the decision on purpose.
     * This is the local-development hatch, kept off the screen so nobody
     * weakens transport security while clicking through options trying to
     * make a request work.
     */
    private static function allowsInsecureTransport(): bool
    {
        return defined('INTEGRITY_ALLOW_INSECURE_TRANSPORT') && INTEGRITY_ALLOW_INSECURE_TRANSPORT;
    }

    /**
     * Attach rate limit headers via rest_post_dispatch, replacing any previous filter.
     *
     * The callback is stored in $this->rateLimitFilter so that:
     *  1. Any previously registered callback is removed first (prevents accumulation).
     *  2. The callback removes itself after firing (one-shot per request).
     *
     * @param int   $rateLimit       The rate limit ceiling for this API key
     * @param array{allowed: bool, remaining: int, reset: int} $rateLimitResult Result from RateLimiter::checkAndIncrement()
     */
    private function attachRateLimitFilter(int $rateLimit, array $rateLimitResult): void
    {
        // Remove any filter left over from a previous call in the same process
        if ($this->rateLimitFilter !== null) {
            remove_filter('rest_post_dispatch', $this->rateLimitFilter);
        }

        $this->rateLimitFilter = function (WP_REST_Response $result) use ($rateLimit, $rateLimitResult): WP_REST_Response {
            foreach ($this->rateLimiter->getHeaders($rateLimit, $rateLimitResult['remaining'], $rateLimitResult['reset']) as $header => $value) {
                // Header values are ints (limit, remaining, reset timestamp);
                // WP_HTTP_Response::header() documents $value as a string.
                $result->header($header, (string) $value);
            }

            // Self-remove so this closure never fires again. Guarded the same
            // way as the removal above: if the property is already null there
            // is nothing registered to remove.
            if ($this->rateLimitFilter !== null) {
                remove_filter('rest_post_dispatch', $this->rateLimitFilter);
            }
            $this->rateLimitFilter = null;

            return $result;
        };

        add_filter('rest_post_dispatch', $this->rateLimitFilter);
    }

    /**
     * Attach a Retry-After header to a pre-authentication refusal.
     *
     * Shares $this->rateLimitFilter with attachRateLimitFilter() rather than
     * adding a second slot: a pre-auth refusal returns immediately, so the
     * two can never both be registered in one request, and the one-shot
     * removal bookkeeping stays in a single place.
     *
     * @param int $retryAfter Seconds until the throttle window closes
     */
    private function attachRetryAfterFilter(int $retryAfter): void
    {
        if ($this->rateLimitFilter !== null) {
            remove_filter('rest_post_dispatch', $this->rateLimitFilter);
        }

        $this->rateLimitFilter = function (WP_REST_Response $result) use ($retryAfter): WP_REST_Response {
            $result->header('Retry-After', (string) $retryAfter);

            if ($this->rateLimitFilter !== null) {
                remove_filter('rest_post_dispatch', $this->rateLimitFilter);
            }
            $this->rateLimitFilter = null;

            return $result;
        };

        add_filter('rest_post_dispatch', $this->rateLimitFilter);
    }

    /**
     * Collect request headers for logging, exposing only a small allowlist
     * of non-sensitive headers useful for debugging.
     *
     * An allowlist is used (rather than a denylist of sensitive headers)
     * so that credential-bearing headers introduced by future integrations
     * — or uncommon variants like X-Auth-Token, X-Forwarded-Authorization,
     * X-Amz-Security-Token — cannot silently leak into logs. Anything not
     * on the list is replaced with "[REDACTED]".
     *
     * Note: WP_REST_Request::get_headers() returns header names lowercased
     * with hyphens converted to underscores (e.g. "X-API-Key" becomes
     * "x_api_key"). The allowlist is keyed in that normalised form.
     *
     * @return array<string, string>
     */
    private function collectRequestHeaders(WP_REST_Request $request): array
    {
        static $allowlist = [
            'accept'            => true,
            'accept_encoding'   => true,
            'accept_language'   => true,
            'content_length'    => true,
            'content_type'      => true,
            'host'              => true,
            'origin'            => true,
            'referer'           => true,
            'user_agent'        => true,
            'x_forwarded_for'   => true,
            'x_forwarded_host'  => true,
            'x_forwarded_proto' => true,
            'x_real_ip'         => true,
            'x_request_id'      => true,
        ];

        $out = [];
        foreach ($request->get_headers() as $name => $values) {
            $joined = is_array($values) ? implode(', ', $values) : (string) $values;
            $key = strtolower((string) $name);
            // Defensive: normalise hyphens in case upstream ever changes behaviour.
            $key = str_replace('-', '_', $key);

            if (isset($allowlist[$key])) {
                $out[$name] = $joined;
            } else {
                $out[$name] = '[REDACTED]';
            }
        }
        return $out;
    }

    /**
     * Extract API key from request.
     */
    private function extractApiKey(WP_REST_Request $request): ?string
    {
        $apiKey = $this->extractApiKeyFromHeaders($request);

        // Inside a batch, a sub-request carries only the headers listed for it
        // in the batch body. One that names no key of its own is sent with the
        // credential on the outer HTTP request, which is the one the client
        // actually authenticated. A sub-request that does name a key is held
        // to that key, so mixing credentials in one batch still works.
        if ($apiKey === null && $this->batchRequest !== null && $this->batchRequest !== $request) {
            $apiKey = $this->extractApiKeyFromHeaders($this->batchRequest);
        }

        return $apiKey;
    }

    /**
     * The key on this request's own headers — Bearer first, X-API-Key
     * second, as Warden's PresentedKey reads them — or null when neither
     * carries one.
     */
    private function extractApiKeyFromHeaders(WP_REST_Request $request): ?string
    {
        $key = PresentedKey::fromRequest($request);

        return $key === '' ? null : $key;
    }

    /**
     * Scopes required by this request's `expand` parameter.
     *
     * getRequiredPermission() keys entirely on the route path, and the query
     * string was never consulted — so `/groups?expand=meetings` was
     * authorised as `groups:read` while transformGroup() attached full
     * meeting records to the response. A key issued with `groups:read` and
     * deliberately *without* `meetings:read` could read meetings anyway.
     *
     * Small blast radius, both being read scopes over data the intergroup
     * publishes. It is here because a permission model that does not hold
     * where it claims to is worth less than one that says less.
     *
     * @return array<int, string> Scopes to require in addition to the route's own
     */
    private function expansionPermissions(WP_REST_Request $request): array
    {
        $expand = $request->get_param('expand');

        if (!is_string($expand) || $expand === '') {
            return [];
        }

        $scopes = [];
        foreach (array_filter(array_map('trim', explode(',', $expand))) as $expansion) {
            $scope = self::EXPANSION_SCOPES[$expansion] ?? null;
            if ($scope !== null) {
                $scopes[] = $scope;
            }
        }

        return array_values(array_unique($scopes));
    }

    /**
     * Get required permission for an endpoint.
     *
     * WordPress matches routes without regard to case, so `/MEMBERS` reaches
     * the members handler and has to need the same scope as `/members`. The
     * route is lower-cased before it is compared for that reason.
     *
     * A route recognised by none of the checks needs the wildcard. It used to
     * need nothing, which is how a differently cased route got past every
     * scope; a route added here without a scope is now refused to a limited
     * key until it is given one.
     */
    private function getRequiredPermission(string $endpoint): string
    {
        $endpoint = strtolower($endpoint);

        // Check registration endpoints before general intergroup-meetings (more specific first)
        if (
            strpos($endpoint, '/intergroup-meetings') !== false
            && (strpos($endpoint, '/register') !== false || strpos($endpoint, '/unregister') !== false)
        ) {
            return 'intergroup-meetings:write';
        }

        // Check intergroup-meetings before meetings/members (substring match)
        if (strpos($endpoint, '/intergroup-meetings') !== false) {
            return 'intergroup-meetings:read';
        }

        if (strpos($endpoint, '/groups') !== false) {
            return 'groups:read';
        }

        if (strpos($endpoint, '/meetings') !== false) {
            return 'meetings:read';
        }

        if (strpos($endpoint, '/members') !== false) {
            if (
                strpos($endpoint, '/update') !== false
                || strpos($endpoint, '/create') !== false
                || strpos($endpoint, '/compliance') !== false
            ) {
                return 'members:write';
            }
            return 'members:read';
        }

        if (strpos($endpoint, '/positions') !== false) {
            return 'positions:read';
        }

        return self::ALL_PERMISSIONS;
    }

    /**
     * Log a failed request.
     */
    private function logFailedRequest(WP_REST_Request $request, int $code, float $startTime, ?int $keyId = null): void
    {
        $this->auditLogger->log(
            $keyId,
            $request->get_route(),
            $request->get_method(),
            $request->get_params(),
            $code,
            microtime(true) - $startTime
        );
    }

    // ── Health Check ────────────────────────────────────────────────────

    /**
     * Health check endpoint (no auth required).
     */
    public function healthCheck(WP_REST_Request $request): WP_REST_Response
    {
        $unityAvailable = class_exists('Unity\\Plugin');

        return new WP_REST_Response([
            'status' => $unityAvailable ? 'healthy' : 'degraded',
            'timestamp' => gmdate('c'),
            'version' => INTEGRITY_VERSION,
            'unity_available' => $unityAvailable,
        ], $unityAvailable ? 200 : 503);
    }
}
