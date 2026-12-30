<?php

declare(strict_types=1);

namespace Integrity\Tests\Unit\Api;

use Integrity\Api\Controllers\ControllerTrait;
use Integrity\Api\Controllers\GroupController;
use Integrity\Api\Controllers\IntergroupMeetingController;
use Integrity\Api\Controllers\MemberController;
use Integrity\Api\Controllers\PositionController;
use Integrity\Api\RestController;
use Integrity\Tests\Support\ContractWorld;
use Unity\Plugin as UnityPlugin;

use function Brain\Monkey\Functions\when;

/*
 * The API as its clients see it.
 *
 * tests/fixtures/contract holds one JSON file per request a client makes: the
 * request, and the whole answer. integrity-sharp and Register commit the same
 * files, and their tests read them. So a field renamed here fails this test,
 * and once the fixture is corrected and copied across, theirs. See "The API
 * contract" in the README.
 */

covers(
    RestController::class,
    GroupController::class,
    PositionController::class,
    MemberController::class,
    IntergroupMeetingController::class,
    ControllerTrait::class
);

const CONTRACT_FIXTURES = __DIR__ . '/../../fixtures/contract/';

/** @return array<string, mixed> */
function contractFixture(string $name): array
{
    return json_decode((string) file_get_contents(CONTRACT_FIXTURES . $name), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * JSON with its keys sorted and laid out one to a line. An empty object and an
 * empty array stay different, as they are to a client.
 */
function contractJson(mixed $value): string
{
    $sort = static function (mixed $value) use (&$sort): mixed {
        if (is_array($value)) {
            return array_map($sort, $value);
        }
        if ($value instanceof \stdClass) {
            $fields = array_map($sort, get_object_vars($value));
            ksort($fields);
            return (object) $fields;
        }
        return $value;
    };
    $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    return json_encode($sort(json_decode(json_encode($value, $flags))), $flags | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/** The answer in a fixture, with {} and [] kept apart. */
function contractAnswer(string $name): \stdClass
{
    return json_decode((string) file_get_contents(CONTRACT_FIXTURES . $name), false, 512, JSON_THROW_ON_ERROR)->response;
}

beforeEach(function () {
    // Core's, which wp-mocks does not carry.
    when('rest_sanitize_boolean')->alias(
        static fn (mixed $value): bool => is_string($value) ? !in_array(strtolower($value), ['', 'false', '0'], true) : (bool) $value
    );
    when('is_ssl')->justReturn(true);

    $this->world = new ContractWorld();
});

afterEach(function () {
    UnityPlugin::setInstance(null);
});

it('answers as the fixture says', function (string $name) {
    $fixture = contractFixture($name);

    $actual = $this->world->send($fixture['request']);

    expect($actual['status'])->toBe($fixture['response']['status'])
        ->and(contractJson($actual['body']))->toBe(contractJson(contractAnswer($name)->body), "{$name} has drifted.");
})->with(array_values(array_diff(
    array_map('basename', (array) glob(CONTRACT_FIXTURES . '*.json')),
    ['batch.json', 'limits.json']
)));

it('answers each request in a batch as the fixture says', function () {
    // The batch envelope is core's, and so are its headers; what is checked
    // here is that Integrity takes each request in one, and its part of the
    // answer.
    $fixture = contractFixture('batch.json');
    $answers = contractAnswer('batch.json')->body->responses;

    expect($fixture['request']['body']['requests'])->toHaveCount(count($answers));
    foreach ($fixture['request']['body']['requests'] as $i => $request) {
        $actual = $this->world->send($request + ['permissions' => $fixture['request']['permissions']]);

        expect($actual['allow_batch'])->toBeTrue()
            ->and($actual['status'])->toBe($answers[$i]->status)
            ->and(contractJson($actual['body']))->toBe(contractJson($answers[$i]->body), "Answer {$i} in batch.json has drifted.");
    }
});

it('takes as many as the limits fixture says, and no more', function () {
    $limits = contractFixture('limits.json');

    foreach (['groups', 'meetings', 'positions', 'members', 'intergroup-meetings'] as $list) {
        $path = "/integrity/v1/{$list}";
        expect($this->world->accepts('GET', $path, 'per_page', (string) $limits['per_page']))->toBeTrue($path)
            ->and($this->world->accepts('GET', $path, 'per_page', (string) ($limits['per_page'] + 1)))->toBeFalse($path);
    }

    expect(RestController::MAX_BATCH_SIZE)->toBe($limits['batch']);
});
