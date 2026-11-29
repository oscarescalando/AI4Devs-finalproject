<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Event;
use App\Support\LogContext;
use App\Support\RequestContextProcessor;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Monolog\Formatter\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * ISSUE-099/RNF-24 (TQ-052, plan TQ-051) — Logs estructurados JSON: una
 * línea = un evento parseable. Los canales `app` y `errors` formatean JSON
 * con archivos separados, el procesador inyecta el contexto técnico de la
 * petición (request_id, método, ruta, evento, cuenta por id interno) y el
 * contexto NUNCA lleva PII (documento, correo, nombre).
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

it('los canales app y errors formatean JSON en archivos separados', function () {
    $app = Log::channel('app');
    $errors = Log::channel('errors');

    expect($app->getHandlers()[0]->getFormatter())->toBeInstanceOf(JsonFormatter::class)
        ->and($errors->getHandlers()[0]->getFormatter())->toBeInstanceOf(JsonFormatter::class)
        ->and($errors->getHandlers()[0]->getUrl())->not->toBe($app->getHandlers()[0]->getUrl());
});

it('el procesador inyecta el contexto técnico en el extra de cada registro', function () {
    $context = new LogContext;
    $context->merge(['request_id' => 'abc12345', 'method' => 'GET', 'path' => '/events/x/entries', 'event_ulid' => '01ABCDEFABCDEFABCDEFABCDEF', 'account_id' => 7]);

    $processor = new RequestContextProcessor($context);

    $record = $processor(new LogRecord(
        datetime: new DateTimeImmutable('2026-11-29 10:00:00'),
        channel: 'app',
        level: Level::Info,
        message: 'test.event',
        context: ['k' => 'v'],
    ));

    expect($record->extra)
        ->toBe([
            'request_id' => 'abc12345',
            'method' => 'GET',
            'path' => '/events/x/entries',
            'event_ulid' => '01ABCDEFABCDEFABCDEFABCDEF',
            'account_id' => 7,
        ])
        ->and($record->message)->toBe('test.event')
        ->and($record->context)->toBe(['k' => 'v']);
});

it('el middleware fija request_id, metodo, ruta, evento y cuenta autenticada', function () {
    $account = Account::factory()->create();
    $account->assignRole('organizer');

    $suffix = str()->random(6);
    $event = Event::query()->create([
        'name' => "Logs $suffix",
        'slug' => "logs-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);

    $this->actingAs($account)
        ->get(route('events.entries', $event->ulid))
        ->assertOk();

    $fields = app(LogContext::class)->all();

    expect($fields['request_id'])->toBeString()->toHaveLength(8)
        ->and($fields['method'])->toBe('GET')
        ->and($fields['path'])->toBe('/events/'.$event->ulid.'/entries')
        ->and($fields['event_ulid'])->toBe($event->ulid)
        ->and($fields['account_id'])->toBe($account->id);

    // Sin PII en el contexto técnico: ni correo, ni documento, ni nombre.
    $flat = implode(' ', array_map(
        static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
        $fields,
    ));

    expect($flat)
        ->not->toContain($account->email)
        ->not->toContain((string) $account->person->document)
        ->not->toContain($account->person->first_name);
});

it('las peticiones de invitado llevan contexto sin cuenta ni evento', function () {
    $this->get(route('login'))->assertOk();

    $fields = app(LogContext::class)->all();

    expect($fields)->toHaveKeys(['request_id', 'method', 'path'])
        ->and($fields)->not->toHaveKey('account_id')
        ->and($fields)->not->toHaveKey('event_ulid');
});
