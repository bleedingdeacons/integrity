<?php

declare(strict_types=1);

namespace Integrity\Tests\Unit\Api\Controllers;

use Integrity\Api\Controllers\ControllerTrait;
use Integrity\Api\Controllers\GroupController;
use Integrity\Auth\AuditLogger;
use Mockery;
use Mockery\MockInterface;
use Unity\Core\Interfaces\Container;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupFinder;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Testing\Doubles\InMemoryGroupFinder;
use Unity\Plugin as UnityPlugin;

/*
 * Tests for GroupController's REST handlers (transformGroup is covered
 * separately in GroupControllerTest).
 *
 * The controller reaches its repository through Unity\Plugin::getContainer(),
 * so each test installs a Plugin around a container double with Unity's own
 * Plugin::setInstance(), and clears it afterwards. This used to be an alias
 * mock of Unity\Plugin, which defines the class for the rest of the process
 * and so forced every test into a process of its own.
 */

covers(GroupController::class, ControllerTrait::class);

/** @return Group&MockInterface */
function handlersGroupDouble(int $id = 1, string $title = 'Tuesday Group', int $district = 42)
{
    $g = Mockery::mock(Group::class);
    $g->shouldReceive('getId')->andReturn($id);
    $g->shouldReceive('isValid')->andReturn(true);
    $g->shouldReceive('getTitle')->andReturn($title);
    $g->shouldReceive('getEmail')->andReturn('group@example.com');
    $g->shouldReceive('getPhone')->andReturn('555');
    $g->shouldReceive('getWebsite')->andReturn('https://example.com');
    $g->shouldReceive('getLink')->andReturn('/group/1');
    $g->shouldReceive('getGroupNotes')->andReturn('Notes');
    $g->shouldReceive('getDistrictId')->andReturn($district);
    $g->shouldReceive('getLastContact')->andReturn('2024-01-01');
    $g->shouldReceive('getMeetings')->andReturn([]);
    $g->shouldReceive('getContacts')->andReturn([]);
    $g->shouldReceive('getVenmo')->andReturn('@g');
    $g->shouldReceive('getPaypal')->andReturn('');
    $g->shouldReceive('getSquare')->andReturn('');
    $g->shouldReceive('hasContributionOptions')->andReturn(true);
    $g->shouldReceive('getUpdated')->andReturn('2024-06-01 10:00:00');
    return $g;
}

beforeEach(function () {
    $this->repo = Mockery::mock(GroupRepository::class);

    $container = Mockery::mock(Container::class);
    $container->shouldReceive('get')->with(GroupRepository::class)->andReturn($this->repo);
    $this->finder = new InMemoryGroupFinder();
    $container->shouldReceive('get')->with(GroupFinder::class)->andReturnUsing(fn () => $this->finder);

    UnityPlugin::setInstance(UnityPlugin::create($container));

    $auditLogger = Mockery::mock(AuditLogger::class);
    $auditLogger->shouldReceive('log');

    $this->controller = new GroupController($auditLogger);

    $this->makeRequest = fn (array $params = []): object => $this->createMockRequest(array_merge([
        'per_page' => 100,
        'page' => 1,
        'search' => '',
        'district_id' => null,
        'expand' => '',
        '_integrity_start_time' => microtime(true),
        '_integrity_key_data' => ['api_key_id' => 1, 'permissions' => ['groups:read']],
    ], $params));
});

afterEach(function () {
    UnityPlugin::setInstance(null);
});

it('returns a paginated list of groups', function () {
    $this->finder = new InMemoryGroupFinder([handlersGroupDouble(1), handlersGroupDouble(2, 'Thursday')]);

    $response = $this->controller->getGroups(($this->makeRequest)());

    expect($response->get_status())->toBe(200);
    $data = $response->get_data();
    expect($data['data'])->toHaveCount(2)
        ->and($data['data'][0]['title'])->toBe('Tuesday Group')
        ->and($data['data'][0])->toHaveKey('meeting_ids')
        ->and($data['meta']['total'])->toBe(2);
});

it('filters groups by district and name, a page at a time', function () {
    $this->finder = new InMemoryGroupFinder([
        handlersGroupDouble(1, 'Tuesday Early'),
        handlersGroupDouble(2, 'Tuesday Late'),
        handlersGroupDouble(3, 'Tuesday Late', 7),
        handlersGroupDouble(4, 'Friday'),
    ]);

    $body = $this->controller->getGroups(($this->makeRequest)([
        'district_id' => 42, 'search' => 'tuesday', 'page' => 2, 'per_page' => 1,
    ]))->get_data();

    expect(array_column($body['data'], 'id'))->toBe([2])
        ->and($body['meta']['total'])->toBe(2);
});

it('returns 500 when listing groups fails', function () {
    $this->finder = Mockery::mock(GroupFinder::class);
    $this->finder->shouldReceive('find')->andThrow(new \RuntimeException('boom'));

    expect($this->controller->getGroups(($this->makeRequest)())->get_status())->toBe(500);
});

it('returns a single group', function () {
    $this->repo->shouldReceive('findById')->once()->with(5)->andReturn(handlersGroupDouble(5, 'Friday'));

    $response = $this->controller->getGroup(($this->makeRequest)(['id' => 5]));

    expect($response->get_status())->toBe(200)
        ->and($response->get_data()['data']['title'])->toBe('Friday');
});

it('returns 404 when the group is missing', function () {
    $this->repo->shouldReceive('findById')->once()->with(9)->andReturn(null);

    expect($this->controller->getGroup(($this->makeRequest)(['id' => 9]))->get_status())->toBe(404);
});

it('batch-gets groups mapped by id and short-circuits on empty', function () {
    expect($this->controller->batchGetGroups($this->finder, []))->toBe([])
        ->and($this->finder->asked)->toBe([]);

    $finder = new InMemoryGroupFinder(array_map(handlersGroupDouble(...), [3, 4, 5]));
    expect(array_keys($this->controller->batchGetGroups($finder, [3, 4])))->toBe([3, 4]);
});
