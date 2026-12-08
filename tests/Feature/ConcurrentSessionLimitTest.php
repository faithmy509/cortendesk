<?php

/*
 * A configurable number of live remote-control sessions per account (5 by
 * default). A RustDesk session is P2P and cannot be refused by the console,
 * so the cap is enforced by marking the oldest row's disconnect_requested_at
 * — the device closes it on its next heartbeat (docs/client-api.md §8).
 */

use App\Console\Commands\EnforceConcurrentSessions;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\User;

function controllingDevice(User $user, string $id): Device
{
    return Device::create([
        'rustdesk_id' => $id,
        'uuid' => 'uuid-'.$id,
        'user_id' => $user->id,
        'status' => Device::STATUS_ACTIVE,
    ]);
}

/** Authorise a control session from $peer to $target, as the client posts it. */
function authorizeControl(string $peer, string $target, int $connId): AuditConnection
{
    test()->call('POST', '/api/audit/conn', [], [], [], ['CONTENT_TYPE' => 'application/json'],
        '{"peer":["'.$peer.'","Controller"],"type":0,"id":"'.$target.'","uuid":"u","conn_id":'.$connId.',"session_id":'.(9000 + $connId).'}',
    )->assertOk();

    return AuditConnection::where('rustdesk_id', $target)->where('conn_id', $connId)->sole();
}

it('asks the older session to close when the account opens a second one', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-1');

    $first = authorizeControl('ctl-1', 'desk-a', 11);
    $second = authorizeControl('ctl-1', 'desk-b', 12);

    expect($first->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull()
        ->and(AuditConnection::whereNull('closed_at')->whereNull('disconnect_requested_at')->count())->toBe(1);
});

it('does not touch sessions belonging to a different account', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    controllingDevice($alice, 'ctl-alice');
    controllingDevice($bob, 'ctl-bob');

    $aliceFirst = authorizeControl('ctl-alice', 'desk-1', 21);
    authorizeControl('ctl-bob', 'desk-2', 22);

    expect($aliceFirst->fresh()->disconnect_requested_at)->toBeNull();
});

it('lets administrators keep several sessions', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $admin = User::factory()->admin()->create();
    controllingDevice($admin, 'ctl-admin');

    $first = authorizeControl('ctl-admin', 'desk-3', 31);
    $second = authorizeControl('ctl-admin', 'desk-4', 32);

    expect($first->fresh()->disconnect_requested_at)->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull();
});

it('does nothing when the limit is disabled', function () {
    config()->set('ourdesk.max_active_sessions', 0);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-off');

    $first = authorizeControl('ctl-off', 'desk-5', 41);
    authorizeControl('ctl-off', 'desk-6', 42);

    expect($first->fresh()->disconnect_requested_at)->toBeNull();
});

it('keeps the newest sessions when the limit is above one', function () {
    config()->set('ourdesk.max_active_sessions', 2);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-two');

    $first = authorizeControl('ctl-two', 'desk-7', 51);
    $second = authorizeControl('ctl-two', 'desk-8', 52);
    $third = authorizeControl('ctl-two', 'desk-9', 53);

    expect($first->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull()
        ->and($third->fresh()->disconnect_requested_at)->toBeNull();
});

it('ignores sessions of other types and already closed sessions', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-types');

    $control = AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 61, 'rustdesk_id' => 'desk-10',
        'from_peer' => 'ctl-types', 'conn_type' => 0, 'session_id' => '9061',
    ]);
    AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 62, 'rustdesk_id' => 'desk-11',
        'from_peer' => 'ctl-types', 'conn_type' => 1, 'session_id' => '9062',
    ]);
    AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 63, 'rustdesk_id' => 'desk-12',
        'from_peer' => 'ctl-types', 'conn_type' => 0, 'session_id' => '9063',
        'closed_at' => now()->subMinute(),
    ]);

    $fresh = authorizeControl('ctl-types', 'desk-13', 64);

    expect($control->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($fresh->fresh()->disconnect_requested_at)->toBeNull();
});

it('the scheduled sweep caps sessions opened without the real-time hook', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-sweep');

    $first = AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 71, 'rustdesk_id' => 'desk-14',
        'from_peer' => 'ctl-sweep', 'conn_type' => 0, 'session_id' => '9071',
    ]);
    $second = AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 72, 'rustdesk_id' => 'desk-15',
        'from_peer' => 'ctl-sweep', 'conn_type' => 0, 'session_id' => '9072',
    ]);

    $this->artisan(EnforceConcurrentSessions::class)->assertSuccessful();

    expect($first->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull();
});

it('a sweep does not reset the retry timer of a session already asked to close', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-retry');

    $askedAt = now()->subMinutes(3);
    $old = AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 81, 'rustdesk_id' => 'desk-16',
        'from_peer' => 'ctl-retry', 'conn_type' => 0, 'session_id' => '9081',
        'disconnect_requested_at' => $askedAt, 'disconnect_sent_at' => $askedAt,
    ]);
    $current = AuditConnection::create([
        'action' => 'authorized', 'conn_id' => 82, 'rustdesk_id' => 'desk-17',
        'from_peer' => 'ctl-retry', 'conn_type' => 0, 'session_id' => '9082',
    ]);

    $this->artisan(EnforceConcurrentSessions::class)->assertSuccessful();

    expect($old->fresh()->disconnect_requested_at->equalTo($askedAt))->toBeTrue()
        ->and($current->fresh()->disconnect_requested_at)->toBeNull();
});

it('caps unregistered controlling peers by their own id', function () {
    config()->set('ourdesk.max_active_sessions', 1);

    $first = authorizeControl('stranger-pc', 'desk-18', 91);
    $second = authorizeControl('stranger-pc', 'desk-19', 92);

    expect($first->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull();
});

it('allows five live sessions by default', function () {
    config()->set('ourdesk.max_active_sessions', 5);
    $user = User::factory()->create();
    controllingDevice($user, 'ctl-default');

    $sessions = [];
    foreach (range(1, 6) as $n) {
        $sessions[] = authorizeControl('ctl-default', 'desk-default-'.$n, 100 + $n);
    }

    expect($sessions[0]->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(collect($sessions)->slice(1)->every(fn ($s) => $s->fresh()->disconnect_requested_at === null))->toBeTrue()
        ->and(AuditConnection::whereNull('closed_at')->whereNull('disconnect_requested_at')->count())->toBe(5);
});

it('uses the per-account limit instead of the installation default', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create(['max_sessions' => 3]);
    controllingDevice($user, 'ctl-custom');

    $first = authorizeControl('ctl-custom', 'desk-custom-1', 111);
    $second = authorizeControl('ctl-custom', 'desk-custom-2', 112);
    $third = authorizeControl('ctl-custom', 'desk-custom-3', 113);
    $fourth = authorizeControl('ctl-custom', 'desk-custom-4', 114);

    expect($first->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($second->fresh()->disconnect_requested_at)->toBeNull()
        ->and($third->fresh()->disconnect_requested_at)->toBeNull()
        ->and($fourth->fresh()->disconnect_requested_at)->toBeNull();
});

it('treats a per-account zero as uncapped', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create(['max_sessions' => 0]);
    controllingDevice($user, 'ctl-free');

    $sessions = [
        authorizeControl('ctl-free', 'desk-free-1', 121),
        authorizeControl('ctl-free', 'desk-free-2', 122),
        authorizeControl('ctl-free', 'desk-free-3', 123),
    ];

    expect(collect($sessions)->every(fn ($s) => $s->fresh()->disconnect_requested_at === null))->toBeTrue();
});

it('the scheduled sweep honours the per-account limit', function () {
    config()->set('ourdesk.max_active_sessions', 1);
    $user = User::factory()->create(['max_sessions' => 2]);
    controllingDevice($user, 'ctl-sweep-custom');

    $rows = [];
    foreach (range(1, 3) as $n) {
        $rows[] = AuditConnection::create([
            'action' => 'authorized', 'conn_id' => 130 + $n, 'rustdesk_id' => 'desk-sweep-'.$n,
            'from_peer' => 'ctl-sweep-custom', 'conn_type' => 0, 'session_id' => '913'.$n,
        ]);
    }

    $this->artisan(EnforceConcurrentSessions::class)->assertSuccessful();

    expect($rows[0]->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and($rows[1]->fresh()->disconnect_requested_at)->toBeNull()
        ->and($rows[2]->fresh()->disconnect_requested_at)->toBeNull();
});
