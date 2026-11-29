<?php

declare(strict_types=1);

use App\Models\Account;
use App\Models\Event;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * ISSUE-167 (TQ-058) — Navegación de la superficie pública: menú superior
 * compartido (marca, Inicio, Acerca de, acceso a sesión y conmutador de
 * tema claro/oscuro) y pie con copyright y año en portada, evento y la
 * nueva página Acerca de (resumen del aplicativo).
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolesPermissionsSeeder::class);
});

function navEvent(): Event
{
    $suffix = strtolower(str()->random(6));

    return Event::query()->create([
        'name' => "Nav $suffix",
        'slug' => "nav-$suffix",
        'date' => '2026-12-05',
        'timezone' => 'America/Caracas',
        'status' => 'live',
    ]);
}

it('la portada lleva menu, conmutador de tema y pie con copyright', function () {
    $html = (string) $this->get('/')->assertOk()->getContent();

    expect($html)
        ->toContain(__('ui.public.nav_home'))
        ->toContain(__('ui.public.nav_about'))
        ->toContain(__('ui.public.nav_login'))
        ->toContain(route('about'))
        ->toContain(route('login'))
        ->toContain(__('ui.public.theme_toggle'))
        ->toContain('© '.now()->year.' TDChronos');
});

it('la pantalla del evento publica lleva el mismo menu y pie', function () {
    $event = navEvent();

    $html = (string) $this->get('/e/'.$event->slug)->assertOk()->getContent();

    expect($html)
        ->toContain(__('ui.public.nav_about'))
        ->toContain(__('ui.public.theme_toggle'))
        ->toContain('© '.now()->year.' TDChronos');
});

it('acerca de es publica, usa el layout y resume el aplicativo', function () {
    $html = (string) $this->get(route('about'))->assertOk()->getContent();

    expect($html)
        ->toContain(__('ui.public.about_title'))
        ->toContain(__('ui.public.about_summary'))
        ->toContain(__('ui.public.nav_home'))
        ->toContain('© '.now()->year.' TDChronos');
});

it('autenticado ve el enlace al panel en vez del login', function () {
    $account = Account::factory()->create();
    $account->assignRole('organizer');

    $html = (string) $this->actingAs($account)
        ->get('/')
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain(route('panel.home'))
        ->not->toContain(__('ui.public.nav_login'));
});
