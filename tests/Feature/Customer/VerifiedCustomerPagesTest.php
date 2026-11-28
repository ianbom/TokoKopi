<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;

uses(RefreshDatabase::class);

it('redirects unverified customers away from protected customer pages', function (string $routeName) {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)
        ->get(route($routeName))
        ->assertRedirect('/email/verify');
})->with([
    'profile' => 'my-profile',
    'cart' => 'cart',
    'checkout' => 'checkout',
    'orders' => 'my-order',
    'wishlist' => 'my-wishlist',
    'notifications' => 'notifications',
    'addresses' => 'manage-address',
]);

it('allows verified customers to access protected customer pages', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get(route('my-profile'))
        ->assertOk();

    $this->get(route('my-profile'), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $response->viewData('page')['version'],
    ])->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'customer/profile/my-profile');
});

it('limits preload headers without removing assets from the HTML', function () {
    $assets = collect(range(1, 38))->mapWithKeys(fn (int $index): array => [
        "https://deklase.com/build/assets/chunk-{$index}.js" => ['rel="modulepreload"', 'as="script"'],
    ]);
    $html = $assets->keys()->map(fn (string $url): string => '<link rel="modulepreload" href="'.$url.'">')->implode('');

    Vite::shouldReceive('preloadedAssets')->andReturn($assets->all());
    Route::middleware('web')->get('/preload-header-probe', fn () => response($html));

    $response = $this->get('/preload-header-probe')->assertOk()->assertContent($html);

    expect(substr_count($response->headers->get('Link'), 'rel="modulepreload"'))->toBe(10);
});
