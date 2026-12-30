<?php

declare(strict_types=1);

namespace Integrity\Tests\Support;

use BleedingDeacons\WpMocks\WpState;
use Integrity\Api\Controllers\GroupController;
use Integrity\Api\Controllers\IntergroupMeetingController;
use Integrity\Api\Controllers\MeetingController;
use Integrity\Api\Controllers\MemberController;
use Integrity\Api\Controllers\PositionController;
use Integrity\Api\RestController;
use Integrity\Auth\ApiKeyManager;
use Integrity\Auth\AuditLogger;
use Integrity\Auth\PreAuthThrottle;
use Integrity\Auth\RateLimiter;
use Mockery;
use ReflectionMethod;
use Unity\Contacts\Interfaces\Contact;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupFinder;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Groups\Interfaces\GroupView;
use Unity\Groups\Interfaces\GroupViewFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingFinder;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingRepository;
use Unity\Meetings\Interfaces\MeetingFinder;
use Unity\Meetings\Interfaces\MeetingRepository;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\PreferredContact;
use Unity\Plugin as UnityPlugin;
use Unity\Positions\Interfaces\PositionFinder;
use Unity\Positions\Interfaces\PositionRepository;
use Unity\Positions\Interfaces\PositionView;
use Unity\Positions\Interfaces\PositionViewFactory;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicy;
use Unity\PrivacyPolicies\Interfaces\PrivacyPolicyRepository;
use Unity\Testing\Doubles\FakeContainer;
use Unity\Testing\Doubles\GroupStub;
use Unity\Testing\Doubles\InMemoryGroupFinder;
use Unity\Testing\Doubles\InMemoryIntergroupMeetingFinder;
use Unity\Testing\Doubles\InMemoryMeetingFinder;
use Unity\Testing\Doubles\InMemoryMemberFinder;
use Unity\Testing\Doubles\InMemoryPositionFinder;
use Unity\Testing\Doubles\LocationStub;
use Unity\Testing\Doubles\MeetingStub;
use Unity\Testing\Doubles\MemberStub;
use Unity\Testing\Doubles\PositionStub;

/**
 * A small invented intergroup behind Integrity's real routes, for ContractTest.
 *
 * A request goes the way WordPress sends it: matched against the routes
 * RestController registers, held to their argument rules, passed through the
 * real permission check, and answered by the real controller. Only Unity's
 * repositories and the key lookup are stood in for.
 *
 * Nobody here is real. The telephone numbers are Ofcom's reserved ones.
 */
final class ContractWorld
{
    private const API_KEY = 'int_contract';

    private const RATE_LIMIT = ['X-RateLimit-Limit' => 1000, 'X-RateLimit-Remaining' => 999, 'X-RateLimit-Reset' => 1790000000];

    /** @var array<int, array<string, mixed>> MemberStub's constructor arguments, by member id. */
    private array $members;

    /** @var array<int, string> Scopes the key in use holds. */
    private array $permissions = [];

    public function __construct()
    {
        WpState::$posts[101] = new \WP_Post(['ID' => 101, 'post_title' => 'Riverside Thursday']);
        WpState::$posts[102] = new \WP_Post(['ID' => 102, 'post_title' => 'Harbour Newcomers']);

        $this->members = [
            401 => [
                'anonymousName' => 'Alex T',
                'showAnonymousName' => true,
                'showMemberProfile' => true,
                'anonymousProfile' => 'Happy to help newcomers.',
                'intergroupPosition' => 301,
                'intergroupPositionRotation' => '2028-04-01',
                'homeGroup' => 101,
                'isGSR' => true,
                'meetingPO' => '201',
                'personalEmail' => 'alex@example.org',
                'mobileNumber' => '07700 900123',
                'landlineNumber' => '0117 496 0123',
                'preferredContact' => PreferredContact::Landline,
                'gdprAccepted' => true,
                'gdprAcceptedAt' => '2026-05-06 18:30:00',
                'gdprAcceptanceVersion' => '2.1',
                'gdprAcceptanceMethod' => 'register-app',
                'gdprAcceptanceStatement' => 'We keep your name and number.',
                'updated' => '2026-05-06 18:30:05',
            ],
            // Everything a member can be without.
            402 => ['anonymousName' => 'Sam W', 'updated' => '2026-01-02 03:04:05'],
        ];

        UnityPlugin::setInstance(UnityPlugin::create(new FakeContainer($this->services())));
        $this->registerRoutes();
    }

    /**
     * Send a request, and answer with the status and body a client would get.
     *
     * @param array{method: string, path: string, query?: array<string, scalar>, body?: array<string, mixed>, permissions: ?array<int, string>} $request
     * @return array{status: int, body: mixed, allow_batch: bool}
     */
    public function send(array $request): array
    {
        // A query string is text, whatever the client meant by it.
        $params = array_map(
            static fn (mixed $value): string => (string) $value,
            $request['query'] ?? []
        ) + ($request['body'] ?? []);

        [$route, $urlParams] = $this->match($request['method'], $request['path']);
        $params = $urlParams + $params;

        $unknown = array_diff(array_keys($params), array_keys($route['args']));
        if ($unknown !== []) {
            throw new \RuntimeException($request['path'] . ' takes no "' . implode('", "', $unknown) . '".');
        }

        $params = $this->validated($request['path'], $route['args'], $params);
        $this->permissions = $request['permissions'] ?? [];
        $wpRequest = $this->wpRequest($request, $params);

        $allowed = ($route['permission_callback'])($wpRequest);
        if ($allowed instanceof \WP_Error) {
            // As core's rest_convert_error_to_response() lays a WP_Error out.
            $answer = [
                'status' => $allowed->get_error_data()['status'],
                'body' => [
                    'code' => $allowed->get_error_code(),
                    'message' => $allowed->get_error_message(),
                    'data' => $allowed->get_error_data(),
                ],
            ];
        } else {
            $response = ($route['callback'])($wpRequest);
            $answer = ['status' => $response->get_status(), 'body' => $response->get_data()];
        }

        return $answer + ['allow_batch' => ($route['allow_batch'] ?? []) === ['v1' => true]];
    }

    /** Whether a route takes this value for one of its parameters. */
    public function accepts(string $method, string $path, string $parameter, mixed $value): bool
    {
        [$route] = $this->match($method, $path);

        return (bool) ($route['args'][$parameter]['validate_callback'])($value);
    }

    // ── WordPress' part ─────────────────────────────────────────────────

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private function match(string $method, string $path): array
    {
        foreach (WpState::$restRoutes as $route) {
            $pattern = '@^/' . $route['namespace'] . $route['route'] . '$@';
            if ($route['args']['methods'] === $method && preg_match($pattern, $path, $found) === 1) {
                return [$route['args'], array_filter($found, 'is_string', ARRAY_FILTER_USE_KEY)];
            }
        }

        throw new \RuntimeException("No route takes {$method} {$path}.");
    }

    /**
     * @param array<string, array<string, mixed>> $args
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function validated(string $path, array $args, array $params): array
    {
        foreach ($args as $name => $rules) {
            if (!array_key_exists($name, $params)) {
                if ($rules['required'] ?? false) {
                    throw new \RuntimeException("{$path} needs \"{$name}\".");
                }
                if (array_key_exists('default', $rules)) {
                    $params[$name] = $rules['default'];
                }
                continue;
            }

            if (isset($rules['validate_callback']) && !$rules['validate_callback']($params[$name])) {
                throw new \RuntimeException("{$path} refuses this \"{$name}\": " . json_encode($params[$name]));
            }
            if (isset($rules['sanitize_callback'])) {
                $params[$name] = $rules['sanitize_callback']($params[$name]);
            }
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $params
     */
    private function wpRequest(array $request, array $params): object
    {
        $headers = $request['permissions'] === null ? [] : ['authorization' => 'Bearer ' . self::API_KEY];

        $wpRequest = Mockery::mock('WP_REST_Request');
        $wpRequest->shouldReceive('get_param')->andReturnUsing(function (string $key) use (&$params) {
            return $params[$key] ?? null;
        });
        $wpRequest->shouldReceive('has_param')->andReturnUsing(function (string $key) use (&$params) {
            return array_key_exists($key, $params);
        });
        $wpRequest->shouldReceive('set_param')->andReturnUsing(function (string $key, mixed $value) use (&$params) {
            $params[$key] = $value;
        });
        $wpRequest->shouldReceive('get_params')->andReturnUsing(function () use (&$params) {
            return $params;
        });
        $wpRequest->shouldReceive('get_header')->andReturnUsing(
            static fn (string $key): ?string => $headers[strtolower($key)] ?? null
        );
        $wpRequest->allows([
            'get_headers' => array_map(static fn (string $value): array => [$value], $headers),
            'get_route' => $request['path'],
            'get_method' => $request['method'],
        ]);

        return $wpRequest;
    }

    private function registerRoutes(): void
    {
        $auditLogger = Mockery::mock(AuditLogger::class);
        $auditLogger->allows(['log' => null, 'getClientIp' => '203.0.113.7']);

        $keys = Mockery::mock(ApiKeyManager::class);
        $keys->shouldReceive('validateKey')->with(self::API_KEY, Mockery::any())->andReturnUsing(
            fn (): array => ['id' => '1', 'rate_limit' => '1000', 'permissions' => $this->permissions]
        );
        $rateLimiter = Mockery::mock(RateLimiter::class);
        $rateLimiter->allows([
            'checkAndIncrement' => ['allowed' => true, 'remaining' => 999, 'reset' => 1790000000],
            'getHeaders' => self::RATE_LIMIT,
        ]);
        $throttle = Mockery::mock(PreAuthThrottle::class);
        $throttle->allows(['isBlocked' => false, 'penalise' => null]);

        $groups = new GroupController($auditLogger);
        $positions = new PositionController($auditLogger);
        $meetings = new MeetingController($auditLogger);

        (new RestController(
            $keys,
            $auditLogger,
            $rateLimiter,
            $throttle,
            $groups,
            $meetings,
            $positions,
            new MemberController($auditLogger, $groups, $positions, $meetings),
            new IntergroupMeetingController($auditLogger)
        ))->register();
    }

    // ── Unity's part ────────────────────────────────────────────────────

    /** @return array<string, object> */
    private function services(): array
    {
        $contact = Mockery::mock(Contact::class);
        $contact->allows([
            'getName' => 'Jo R',
            'getEmail' => 'jo@example.org',
            'getPhone' => '07700 900456',
            'getUpdated' => '2026-03-04 10:00:00',
        ]);

        $inPerson = new MeetingStub(
            id: 201,
            name: 'Riverside Thursday Big Book',
            slug: 'riverside-thursday-big-book',
            location: new LocationStub(
                id: 251,
                name: 'Example Hall',
                address: '1 Example Street',
                city: 'Bristol',
                state: 'England',
                postalCode: 'BS1 0AA',
                country: 'UK',
                region: 'Central',
                notes: 'Ring the side bell.',
                link: 'https://example.org/locations/example-hall/',
                latitude: 51.4545,
                longitude: -2.5879,
                timezone: 'Europe/London',
                updated: '2026-02-03 09:00:00'
            ),
            url: 'https://example.org/meetings/riverside-thursday-big-book/',
            day: 4,
            time: '19:30',
            endTime: '20:45',
            types: ['Open', 'Big Book'],
            state: 'publish',
            contacts: [$contact],
            meta: ['day' => ['4'], 'types' => [['O', 'B']]],
            updated: '2026-03-04 10:00:00'
        );
        $online = new MeetingStub(
            id: 202,
            name: 'Riverside Sunday Online',
            slug: 'riverside-sunday-online',
            url: 'https://example.org/meetings/riverside-sunday-online/',
            day: 0,
            time: '10:00',
            state: 'publish',
            online: true,
            meta: ['day' => ['0']],
            onlineLink: 'https://meet.example.org/riverside',
            onlineNotes: 'Passcode on the group page.',
            updated: '2026-03-05 11:00:00'
        );

        /** @var array<int, Group> $groups */
        $groups = [
            101 => new GroupStub(
                id: 101,
                title: 'Riverside Thursday',
                email: 'riverside@example.org',
                meetings: [$inPerson, $online],
                phone: '0117 496 0456',
                website: 'https://riverside.example.org/',
                districtId: 7,
                groupNotes: 'Meets all year.',
                contacts: [$contact],
                venmo: '@example-riverside',
                paypal: 'example-riverside',
                square: '$exampleriverside',
                lastContact: '2026-04-01',
                contributionOptions: true,
                link: 'https://example.org/groups/riverside-thursday/',
                updated: '2026-04-01 12:00:00'
            ),
            // Everything a group can be without.
            102 => new GroupStub(id: 102, title: 'Harbour Newcomers', updated: '2026-01-02 03:04:05'),
        ];
        $positions = [
            301 => new PositionStub(
                id: 301,
                longName: 'Treasurer of the Intergroup',
                minimumSobriety: 3,
                termYears: 2,
                email: 'treasurer@example.org',
                shortDescription: 'Treasurer',
                summary: 'Looks after the accounts.',
                link: 'https://example.org/positions/treasurer/',
                updated: '2026-02-01 08:00:00'
            ),
            302 => new PositionStub(id: 302, shortDescription: 'Archivist', updated: '2026-01-02 03:04:05'),
            303 => new PositionStub(id: 303, shortDescription: 'Secretary', updated: '2026-01-02 03:04:05'),
        ];

        // 501 has been and gone, with the treasurer's attendance recorded and
        // the archivist's not; 502 is the one a tablet is registering for.
        $intergroupMeetings = [
            501 => $this->intergroupMeeting(501, 'May Intergroup', '2026-05-06', [101, 102], [301, 302]),
            502 => $this->intergroupMeeting(502, 'July Intergroup', '2026-07-01', [], []),
        ];

        $groupRepo = Mockery::mock(GroupRepository::class);
        $positionRepo = Mockery::mock(PositionRepository::class);
        $meetingRepo = Mockery::mock(MeetingRepository::class);
        $meetings = [201 => $inPerson, 202 => $online];
        $intergroupMeetingRepo = Mockery::mock(IntergroupMeetingRepository::class);
        $intergroupMeetingRepo->allows(['save' => true]);
        $memberRepo = Mockery::mock(MemberRepository::class);

        $this->answerFrom($groupRepo, static fn (): array => $groups);
        $this->answerFrom($positionRepo, static fn (): array => $positions);
        $this->answerFrom($meetingRepo, static fn (): array => $meetings);
        $this->answerFrom($intergroupMeetingRepo, static fn (): array => $intergroupMeetings);
        $this->answerFrom($memberRepo, fn (): array => $this->memberList());

        $memberRepo->shouldReceive('create')->andReturnUsing(function (string $name): int {
            $this->members[403] = ['anonymousName' => $name];
            return 403;
        });
        // The write itself is MemberFactory's or MemberRevisor's, below.
        $memberRepo->allows(['save' => true]);

        $policy = Mockery::mock(PrivacyPolicy::class);
        $policy->allows(['getPolicy' => 'We keep your name and number.']);
        $policies = Mockery::mock(PrivacyPolicyRepository::class);
        $policies->shouldReceive('findById')->with(601)->andReturn($policy);

        $groupAttendance = Mockery::mock(IntergroupMeetingGroupAttendanceRepository::class);
        $groupAttendance->shouldReceive('existsFor')->andReturnUsing(
            static fn (int $meeting, int $group): bool => $intergroupMeetings[$meeting]->hasGroupAttendee($group)
        );
        $groupAttendance->allows(['save' => true, 'deleteFor' => true]);

        $treasurer = Mockery::mock(IntergroupMeetingOfficerAttendance::class);
        $treasurer->allows([
            'getOfficerId' => 301,
            'getOfficerName' => 'Alex T',
            'getPositionName' => 'Treasurer of the Intergroup',
        ]);
        $officerAttendance = Mockery::mock(IntergroupMeetingOfficerAttendanceRepository::class);
        $officerAttendance->shouldReceive('findByIntergroupMeeting')->andReturnUsing(
            static fn (int $meeting): array => $meeting === 501 ? [$treasurer] : []
        );
        $officerAttendance->shouldReceive('existsFor')->andReturnUsing(
            static fn (int $meeting, int $position): bool => $intergroupMeetings[$meeting]->hasOfficerAttendee($position)
        );
        $officerAttendance->allows(['save' => true, 'deleteFor' => true]);

        $groupAttendanceFactory = Mockery::mock(IntergroupMeetingGroupAttendanceFactory::class);
        $groupAttendanceFactory->allows(['createNew' => Mockery::mock(IntergroupMeetingGroupAttendance::class)]);
        $officerAttendanceFactory = Mockery::mock(IntergroupMeetingOfficerAttendanceFactory::class);
        $officerAttendanceFactory->allows(['createNew' => $treasurer]);

        $groupViews = Mockery::mock(GroupViewFactory::class);
        $groupViews->shouldReceive('createFrom')->andReturnUsing(function (int $id): GroupView {
            $view = Mockery::mock(GroupView::class);
            $view->allows(['getMembers' => array_filter(
                $this->memberList(),
                static fn (Member $member): bool => $member->getHomeGroup() === $id
            )]);
            return $view;
        });
        $positionViews = Mockery::mock(PositionViewFactory::class);
        $positionViews->shouldReceive('createFrom')->andReturnUsing(static function (int $id) use ($positions): PositionView {
            $view = Mockery::mock(PositionView::class);
            $view->allows(['getPosition' => $positions[$id], 'getOfficerDisplayName' => 'Alex T']);
            return $view;
        });

        return [
            GroupFinder::class => new InMemoryGroupFinder($groups),
            PositionFinder::class => new InMemoryPositionFinder($positions),
            MeetingFinder::class => new InMemoryMeetingFinder($meetings),
            MemberFinder::class => new InMemoryMemberFinder($this->memberList()),
            IntergroupMeetingFinder::class => new InMemoryIntergroupMeetingFinder($intergroupMeetings),
            GroupRepository::class => $groupRepo,
            PositionRepository::class => $positionRepo,
            MeetingRepository::class => $meetingRepo,
            MemberRepository::class => $memberRepo,
            MemberFactory::class => $this->memberFactory(),
            MemberRevisor::class => $this->memberRevisor(),
            PrivacyPolicyRepository::class => $policies,
            IntergroupMeetingRepository::class => $intergroupMeetingRepo,
            IntergroupMeetingGroupAttendanceRepository::class => $groupAttendance,
            IntergroupMeetingGroupAttendanceFactory::class => $groupAttendanceFactory,
            IntergroupMeetingOfficerAttendanceRepository::class => $officerAttendance,
            IntergroupMeetingOfficerAttendanceFactory::class => $officerAttendanceFactory,
            GroupViewFactory::class => $groupViews,
            PositionViewFactory::class => $positionViews,
        ];
    }

    /**
     * findById() over a list.
     *
     * @param callable(): array<int, object> $all
     */
    private function answerFrom(Mockery\MockInterface $repository, callable $all): void
    {
        $repository->shouldReceive('findById')->andReturnUsing(static fn (int $id): ?object => $all()[$id] ?? null);
    }

    /**
     * @param array<int, int> $groups
     * @param array<int, int> $officers
     */
    private function intergroupMeeting(int $id, string $title, string $date, array $groups, array $officers): IntergroupMeeting
    {
        $meeting = Mockery::mock(IntergroupMeeting::class);
        $meeting->allows([
            'getId' => $id,
            'getTitle' => $title,
            'getDate' => $date,
            'getUpdated' => $date . ' 20:00:00',
            'getGroupAttendees' => $groups,
            'getOfficersAttending' => $officers,
            'addGroupAttendee' => true,
            'removeGroupAttendee' => true,
            'addOfficerAttendee' => true,
            'removeOfficerAttendee' => true,
        ]);
        $meeting->shouldReceive('hasGroupAttendee')->andReturnUsing(static fn (int $group): bool => in_array($group, $groups, true));
        $meeting->shouldReceive('hasOfficerAttendee')->andReturnUsing(static fn (int $officer): bool => in_array($officer, $officers, true));

        return $meeting;
    }

    /** @return array<int, Member> */
    private function memberList(): array
    {
        $members = [];
        foreach ($this->members as $id => $fields) {
            $members[$id] = new MemberStub(...(['id' => $id] + $fields));
        }

        return $members;
    }

    private function memberFactory(): MemberFactory
    {
        $factory = Mockery::mock(MemberFactory::class);
        $factory->shouldReceive('createNew')->andReturnUsing(function (mixed ...$args): Member {
            $fields = $this->named(MemberFactory::class, 'createNew', $args);

            return $this->keep((int) $fields['id'], $fields);
        });

        return $factory;
    }

    private function memberRevisor(): MemberRevisor
    {
        $revisor = Mockery::mock(MemberRevisor::class);
        $revisor->shouldReceive('revise')->andReturnUsing(function (mixed ...$args): Member {
            $fields = $this->named(MemberRevisor::class, 'revise', $args);
            $id = $fields['base']->getId();

            // Unity's rule: a field left null is kept.
            return $this->keep($id, array_filter($fields, static fn (mixed $value): bool => $value !== null) + $this->members[$id]);
        });

        return $revisor;
    }

    /**
     * What was passed, by parameter name: Mockery hands over positions only.
     *
     * @param class-string $interface
     * @param array<int, mixed> $args
     * @return array<string, mixed>
     */
    private function named(string $interface, string $method, array $args): array
    {
        $named = [];
        foreach ((new ReflectionMethod($interface, $method))->getParameters() as $i => $parameter) {
            if (array_key_exists($i, $args)) {
                $named[$parameter->getName()] = $args[$i];
            }
        }

        return $named;
    }

    /** @param array<string, mixed> $fields */
    private function keep(int $id, array $fields): Member
    {
        unset($fields['id'], $fields['base']);
        $this->members[$id] = ['updated' => '2026-07-01 18:30:05'] + $fields;

        return $this->memberList()[$id];
    }
}
