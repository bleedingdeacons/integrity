<?php

declare(strict_types=1);

namespace Integrity\Tests\Unit\Api\Controllers;

use BleedingDeacons\WpMocks\WpState;
use Integrity\Api\Controllers\ControllerTrait;
use Integrity\Api\Controllers\IntergroupMeetingController;
use Integrity\Auth\AuditLogger;
use Mockery;
use Unity\Core\Interfaces\Container;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Groups\Interfaces\GroupViewFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeeting;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingGroupAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendance;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceFactory;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingOfficerAttendanceRepository;
use Unity\IntergroupMeetings\Interfaces\IntergroupMeetingRepository;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Plugin as UnityPlugin;
use Unity\Positions\Interfaces\PositionViewFactory;

/*
 * The exact JSON the attendance endpoints answer with.
 *
 * Register reads these bodies, and decides from them whether a tablet's
 * sign-in was recorded. So each is compared whole: a key renamed, added, moved
 * or given another type is a failure here, not a surprise on a tablet. If one
 * of these has to change, the client has to change first.
 */

covers(IntergroupMeetingController::class, ControllerTrait::class);

/** What the repositories call these two. The bodies below must not care. */
const ATTENDANCE_JSON_GROUP_EXISTS = 'existsForMeetingAndGroup';
const ATTENDANCE_JSON_GROUP_DELETE = 'deleteByIntergroupMeetingAndGroup';
const ATTENDANCE_JSON_OFFICER_EXISTS = 'existsForMeetingAndOfficer';
const ATTENDANCE_JSON_OFFICER_DELETE = 'deleteByIntergroupMeetingAndOfficer';

/** Compare as a client sees it, key order and number types included. */
function attendanceJson(object $response): string
{
    return (string) json_encode($response->get_data(), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
}

beforeEach(function () {
    $this->meeting = Mockery::mock(IntergroupMeeting::class);
    $this->meeting->allows([
        'getId' => 1,
        'getTitle' => 'July Intergroup',
        'getDate' => '2026-07-01',
        'getUpdated' => '2026-07-01 20:00:00',
        'getGroupAttendees' => [10, 11],
        'getOfficersAttending' => [5, 6],
        'addGroupAttendee' => true,
        'removeGroupAttendee' => true,
        'addOfficerAttendee' => true,
        'removeOfficerAttendee' => true,
    ]);
    $this->meeting->shouldReceive('hasGroupAttendee')->andReturn(true)->byDefault();
    $this->meeting->shouldReceive('hasOfficerAttendee')->andReturn(true)->byDefault();

    $this->meetings = Mockery::mock(IntergroupMeetingRepository::class);
    $this->meetings->shouldReceive('findById')->andReturn($this->meeting)->byDefault();
    $this->meetings->shouldReceive('save')->andReturn(true)->byDefault();

    $group = Mockery::mock(Group::class);
    $group->allows(['getTitle' => 'Tuesday Group']);
    $groups = Mockery::mock(GroupRepository::class);
    $groups->allows(['findById' => $group]);

    // Member 20 is the group's GSR, and holds position 5.
    $member = Mockery::mock(Member::class);
    $member->allows(['getHomeGroup' => 10, 'getIntergroupPosition' => 5, 'getId' => 20]);
    $members = Mockery::mock(MemberRepository::class);
    $members->allows(['findById' => $member, 'findAll' => []]);

    $this->groupAttendance = Mockery::mock(IntergroupMeetingGroupAttendanceRepository::class);
    $this->groupAttendance->shouldReceive(ATTENDANCE_JSON_GROUP_EXISTS)->andReturn(false)->byDefault();
    $this->groupAttendance->shouldReceive(ATTENDANCE_JSON_GROUP_DELETE)->andReturn(true)->byDefault();
    $this->groupAttendance->shouldReceive('save')->andReturn(true)->byDefault();

    $officer = Mockery::mock(IntergroupMeetingOfficerAttendance::class);
    $officer->allows(['getOfficerId' => 5, 'getOfficerName' => 'Sam S', 'getPositionName' => 'Chair']);
    $this->officerAttendance = Mockery::mock(IntergroupMeetingOfficerAttendanceRepository::class);
    $this->officerAttendance->shouldReceive('findByIntergroupMeeting')->with(1)->andReturn([$officer])->byDefault();
    $this->officerAttendance->shouldReceive(ATTENDANCE_JSON_OFFICER_EXISTS)->andReturn(false)->byDefault();
    $this->officerAttendance->shouldReceive(ATTENDANCE_JSON_OFFICER_DELETE)->andReturn(true)->byDefault();
    $this->officerAttendance->shouldReceive('save')->andReturn(true)->byDefault();

    $groupFactory = Mockery::mock(IntergroupMeetingGroupAttendanceFactory::class);
    $groupFactory->allows(['createNew' => Mockery::mock(IntergroupMeetingGroupAttendance::class)]);
    $officerFactory = Mockery::mock(IntergroupMeetingOfficerAttendanceFactory::class);
    $officerFactory->allows(['createNew' => Mockery::mock(IntergroupMeetingOfficerAttendance::class)]);

    $groupViews = Mockery::mock(GroupViewFactory::class);
    $groupViews->allows(['createFrom' => null]);
    $positionViews = Mockery::mock(PositionViewFactory::class);
    $positionViews->allows(['createFrom' => null]);

    $services = [
        IntergroupMeetingRepository::class => $this->meetings,
        GroupRepository::class => $groups,
        MemberRepository::class => $members,
        IntergroupMeetingGroupAttendanceRepository::class => $this->groupAttendance,
        IntergroupMeetingOfficerAttendanceRepository::class => $this->officerAttendance,
        IntergroupMeetingGroupAttendanceFactory::class => $groupFactory,
        IntergroupMeetingOfficerAttendanceFactory::class => $officerFactory,
        GroupViewFactory::class => $groupViews,
        PositionViewFactory::class => $positionViews,
    ];
    $container = Mockery::mock(Container::class);
    $container->shouldReceive('get')->andReturnUsing(fn (string $id): object => $services[$id]);
    UnityPlugin::setInstance(UnityPlugin::create($container));

    WpState::$posts[10] = new \WP_Post(['ID' => 10, 'post_title' => 'Tuesday Group']);
    WpState::$posts[11] = new \WP_Post(['ID' => 11, 'post_title' => 'Friday Group']);

    $auditLogger = Mockery::mock(AuditLogger::class);
    $auditLogger->allows(['log' => null]);
    $this->controller = new IntergroupMeetingController($auditLogger);

    $this->previousWpdb = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wpdb'] = (object) ['last_error' => ''];

    $this->request = $this->createMockRequest([
        'id' => 1,
        'group_id' => 10,
        'member_id' => 20,
        'officer_id' => 30,
        'gsr_name' => 'Alex A',
        'gsr_proxy' => true,
        'gsr_proxy_name' => 'Pat P',
        'position_name' => 'Chair',
        'officer_name' => 'Sam S',
        'page' => 1,
        'per_page' => 100,
        'date_from' => null,
        'date_to' => null,
        '_integrity_start_time' => microtime(true),
        '_integrity_key_data' => ['api_key_id' => 1, 'permissions' => ['intergroup_meetings:write']],
    ]);
});

afterEach(function () {
    UnityPlugin::setInstance(null);
    $GLOBALS['wpdb'] = $this->previousWpdb;
});

const ATTENDANCE_JSON_MEETING = '{"id":1,"title":"July Intergroup","date":"2026-07-01",'
    . '"group_attendee_ids":[10,11],'
    . '"group_attendees":[{"id":10,"name":"Tuesday Group"},{"id":11,"name":"Friday Group"}],'
    . '"officers_attending_ids":[5,6],'
    . '"officers_attending":[{"id":5,"officer_id":5,"officer_name":"Sam S","position_name":"Chair"},{"id":6}],'
    . '"attending_groups":[10,11],"attending_officers":[5,6],'
    . '"updated":"2026-07-01T20:00:00.000Z"}';

it('answers with one meeting and who attended', function () {
    $response = $this->controller->getIntergroupMeeting($this->request);

    expect($response->get_status())->toBe(200)
        ->and(attendanceJson($response))->toBe('{"success":true,"data":' . ATTENDANCE_JSON_MEETING . '}');
});

it('answers with a page of meetings and who attended', function () {
    $this->meetings->allows(['findAll' => [$this->meeting], 'count' => 1]);

    $response = $this->controller->getIntergroupMeetings($this->request);

    expect($response->get_status())->toBe(200)
        ->and(attendanceJson($response))->toBe(
            '{"success":true,"data":[' . ATTENDANCE_JSON_MEETING . '],'
            . '"meta":{"total":1,"page":1,"per_page":100,"total_pages":1}}'
        );
});

it('answers a group registration', function () {
    $response = $this->controller->registerIntergroupMeetingAttendee($this->request);

    expect($response->get_status())->toBe(201)
        ->and(attendanceJson($response))->toBe(
            '{"success":true,"data":{"intergroup_meeting_id":1,"group_id":10,"member_id":20,'
            . '"meeting_group":"Tuesday Group","gsr_name":"Alex A","gsr_proxy":true,"gsr_proxy_name":"Pat P",'
            . '"registered":true}}'
        );
});

it('answers a group already registered', function () {
    $this->groupAttendance->shouldReceive(ATTENDANCE_JSON_GROUP_EXISTS)->with(1, 10)->andReturn(true);

    $response = $this->controller->registerIntergroupMeetingAttendee($this->request);

    expect($response->get_status())->toBe(409)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"already_registered",'
            . '"message":"Group is already registered for this intergroup meeting"}}'
        );
});

it('answers a group whose record could not be saved', function () {
    $this->groupAttendance->shouldReceive('save')->andReturn(false);

    $response = $this->controller->registerIntergroupMeetingAttendee($this->request);

    expect($response->get_status())->toBe(500)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"attendance_save_failed","message":"Failed to save attendance record"}}'
        );
});

it('answers a group whose meeting could not be saved, and takes its record back out', function () {
    $this->meetings->shouldReceive('save')->andReturn(false);
    $this->groupAttendance->shouldReceive(ATTENDANCE_JSON_GROUP_DELETE)->once()->with(1, 10)->andReturn(true);

    $response = $this->controller->registerIntergroupMeetingAttendee($this->request);

    expect($response->get_status())->toBe(500)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"save_failed","message":"Failed to register attendee"}}'
        );
});

it('answers a group unregistration, and deletes its record', function () {
    $this->groupAttendance->shouldReceive(ATTENDANCE_JSON_GROUP_DELETE)->once()->with(1, 10)->andReturn(true);

    $response = $this->controller->unregisterIntergroupMeetingAttendee($this->request);

    expect($response->get_status())->toBe(200)
        ->and(attendanceJson($response))->toBe(
            '{"success":true,"data":{"intergroup_meeting_id":1,"group_id":10,"registered":false}}'
        );
});

it('answers an officer registration', function () {
    $response = $this->controller->registerIntergroupMeetingOfficer($this->request);

    expect($response->get_status())->toBe(201)
        ->and(attendanceJson($response))->toBe(
            '{"success":true,"data":{"intergroup_meeting_id":1,"officer_id":30,"officer_name":"Sam S",'
            . '"position_name":"Chair","registered":true}}'
        );
});

it('answers an officer already registered, asked for by position', function () {
    // The request names member 30; the record is kept under their position, 5.
    $this->officerAttendance->shouldReceive(ATTENDANCE_JSON_OFFICER_EXISTS)->once()->with(1, 5)->andReturn(true);

    $response = $this->controller->registerIntergroupMeetingOfficer($this->request);

    expect($response->get_status())->toBe(409)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"already_registered",'
            . '"message":"Officer is already registered for this intergroup meeting"}}'
        );
});

it('answers an officer whose record could not be saved', function () {
    $this->officerAttendance->shouldReceive('save')->andReturn(false);

    $response = $this->controller->registerIntergroupMeetingOfficer($this->request);

    expect($response->get_status())->toBe(500)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"attendance_save_failed",'
            . '"message":"Failed to save officer attendance record"}}'
        );
});

it('answers an officer whose meeting could not be saved, and takes their record back out', function () {
    $this->meetings->shouldReceive('save')->andReturn(false);
    $this->officerAttendance->shouldReceive(ATTENDANCE_JSON_OFFICER_DELETE)->once()->with(1, 5)->andReturn(true);

    $response = $this->controller->registerIntergroupMeetingOfficer($this->request);

    expect($response->get_status())->toBe(500)
        ->and(attendanceJson($response))->toBe(
            '{"success":false,"error":{"code":"save_failed","message":"Failed to register officer"}}'
        );
});

it('answers an officer unregistration, and deletes the record', function () {
    $this->officerAttendance->shouldReceive(ATTENDANCE_JSON_OFFICER_DELETE)->once()->with(1, 5)->andReturn(true);

    $response = $this->controller->unregisterIntergroupMeetingOfficer($this->request);

    expect($response->get_status())->toBe(200)
        ->and(attendanceJson($response))->toBe(
            '{"success":true,"data":{"intergroup_meeting_id":1,"officer_id":30,"registered":false}}'
        );
});
