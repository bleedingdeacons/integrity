<?php

declare(strict_types=1);

namespace Integrity\Tests\Unit\Api\Controllers;

use Integrity\Api\Controllers\ControllerTrait;
use Integrity\Api\Controllers\PositionController;
use Integrity\Auth\AuditLogger;
use Mockery;
use Mockery\MockInterface;
use Unity\Core\Interfaces\Container;
use Unity\Plugin as UnityPlugin;
use Unity\Positions\Interfaces\Position;
use Unity\Positions\Interfaces\PositionFinder;
use Unity\Positions\Interfaces\PositionRepository;
use Unity\Testing\Doubles\InMemoryPositionFinder;

/*
 * Tests for PositionController's REST handlers.
 *
 * The controller reaches its repository through Unity\Plugin::getContainer(),
 * so each test installs a Plugin around a container double with Unity's own
 * Plugin::setInstance(), and clears it afterwards. This used to be an alias
 * mock of Unity\Plugin, which defines the class for the rest of the process
 * and so forced every test into a process of its own.
 */

covers(PositionController::class, ControllerTrait::class);

/** @return Position&MockInterface */
function positionDouble(int $id = 1, string $name = 'Chair')
{
    $p = Mockery::mock(Position::class);
    $p->shouldReceive('getId')->andReturn($id);
    $p->shouldReceive('getLongName')->andReturn($name);
    $p->shouldReceive('getShortDescription')->andReturn('Chairs');
    $p->shouldReceive('getSummary')->andReturn('Runs intergroup');
    $p->shouldReceive('getEmail')->andReturn('chair@example.com');
    $p->shouldReceive('getMinimumSobriety')->andReturn(24);
    $p->shouldReceive('getTermYears')->andReturn(3);
    $p->shouldReceive('getLink')->andReturn('/position/1');
    $p->shouldReceive('getUpdated')->andReturn('2024-06-01 10:00:00');
    return $p;
}

beforeEach(function () {
    $this->repo = Mockery::mock(PositionRepository::class);

    $container = Mockery::mock(Container::class);
    $container->shouldReceive('get')->with(PositionRepository::class)->andReturn($this->repo);
    $this->finder = new InMemoryPositionFinder();
    $container->shouldReceive('get')->with(PositionFinder::class)->andReturnUsing(fn () => $this->finder);

    UnityPlugin::setInstance(UnityPlugin::create($container));

    $this->logged = [];
    $auditLogger = Mockery::mock(AuditLogger::class);
    $auditLogger->shouldReceive('log')->andReturnUsing(function (...$logged): void {
        $this->logged[] = $logged[3];
    });

    $this->controller = new PositionController($auditLogger);

    $this->makeRequest = fn (array $params = []): object => $this->createMockRequest(array_merge([
        'per_page' => 100,
        'page' => 1,
        'search' => '',
        '_integrity_start_time' => microtime(true),
        '_integrity_key_data' => ['api_key_id' => 1, 'permissions' => ['positions:read']],
    ], $params));
});

afterEach(function () {
    UnityPlugin::setInstance(null);
});

it('returns a paginated list of positions', function () {
    $this->finder = new InMemoryPositionFinder([positionDouble(1), positionDouble(2, 'Treasurer')]);

    $response = $this->controller->getPositions(($this->makeRequest)());

    expect($response->get_status())->toBe(200);
    $data = $response->get_data();
    expect($data['data'])->toHaveCount(2)
        ->and($data['data'][0]['long_name'])->toBe('Chair')
        ->and($data['data'][0]['minimum_sobriety'])->toBe(24)
        ->and($data['data'][0]['updated'])->toBe('2024-06-01T10:00:00.000Z')
        ->and($data['meta']['total'])->toBe(2);
});

it('searches positions, and logs what it was asked by the API\'s own names', function () {
    $this->finder = new InMemoryPositionFinder([positionDouble(1), positionDouble(2, 'Treasurer')]);

    $body = $this->controller->getPositions(($this->makeRequest)(['search' => 'treas']))->get_data();
    $this->controller->getPositions(($this->makeRequest)());

    expect(array_column($body['data'], 'id'))->toBe([2])
        ->and($body['meta']['total'])->toBe(1)
        ->and($this->logged)->toBe([
            ['per_page' => 100, 'page' => 1, 'search' => 'treas'],
            ['per_page' => 100, 'page' => 1],
        ]);
});

it('returns 500 when listing positions fails', function () {
    $this->finder = Mockery::mock(PositionFinder::class);
    $this->finder->shouldReceive('find')->andThrow(new \RuntimeException('boom'));

    expect($this->controller->getPositions(($this->makeRequest)())->get_status())->toBe(500);
});

it('returns a single position', function () {
    $this->repo->shouldReceive('findById')->once()->with(5)->andReturn(positionDouble(5, 'Sec'));

    $response = $this->controller->getPosition(($this->makeRequest)(['id' => 5]));

    expect($response->get_status())->toBe(200)
        ->and($response->get_data()['data']['long_name'])->toBe('Sec');
});

it('returns 404 when the position is missing', function () {
    $this->repo->shouldReceive('findById')->once()->with(9)->andReturn(null);

    expect($this->controller->getPosition(($this->makeRequest)(['id' => 9]))->get_status())->toBe(404);
});

it('batch-gets positions mapped by id and short-circuits on empty', function () {
    expect($this->controller->batchGetPositions($this->finder, []))->toBe([])
        ->and($this->finder->asked)->toBe([]);

    $finder = new InMemoryPositionFinder(array_map(positionDouble(...), [3, 4, 5]));
    expect(array_keys($this->controller->batchGetPositions($finder, [3, 4])))->toBe([3, 4]);
});
