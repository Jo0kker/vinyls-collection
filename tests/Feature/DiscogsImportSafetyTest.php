<?php

use App\Jobs\ImportDiscogsCollectionJob;
use App\Models\Collection;
use App\Models\CollectionVinyl;
use App\Models\DiscogsImport;
use App\Models\User;
use App\Models\Vinyl;
use App\Services\DiscogsService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
});

test('Discogs authorization returns to the current site instead of a stale configured domain', function () {
    config()->set('services.discogs.redirect', 'https://vinyls-collection.com/discogs/callback');
    Http::fake(['https://api.discogs.com/oauth/request_token' => Http::response(
        'oauth_token=test-token&oauth_token_secret=test-secret', 200
    )]);

    $tokens = app(DiscogsService::class)->getRequestToken('nonce-test');

    expect($tokens['oauth_token'])->toBe('test-token');
    Http::assertSent(fn ($request) => str_contains(
        implode(',', $request->header('Authorization')),
        'oauth_callback="'.route('discogs.callback', ['nonce' => 'nonce-test']).'"'
    ));
});

function discogsSafetyImport(): array
{
    $user = User::factory()->create([
        'discogs_username' => 'example',
        'discogs_oauth_token' => 'test-token',
        'discogs_oauth_token_secret' => 'test-secret',
    ]);
    $collection = Collection::factory()->forUser($user)->create();
    $firstVinyl = Vinyl::factory()->create(['discogs_id' => '123', 'discogs_type' => 'release']);
    $secondVinyl = Vinyl::factory()->create(['discogs_id' => '456', 'discogs_type' => 'release']);

    foreach ([$firstVinyl, $secondVinyl] as $vinyl) {
        CollectionVinyl::factory()->forCollection($collection)->forVinyl($vinyl)
            ->create(['discogs_folder_id' => 12]);
    }

    $import = DiscogsImport::create([
        'user_id' => $user->id,
        'collection_id' => $collection->id,
        'discogs_folder_id' => 12,
        'status' => 'pending',
    ]);

    return [$user, $collection, $import, $firstVinyl, $secondVinyl];
}

test('a Discogs HTTP error fails an import without deleting existing records', function () {
    [$user, $collection, $import] = discogsSafetyImport();
    Http::fake(['https://api.discogs.com/*' => Http::response(['message' => 'rate limit'], 429)]);

    (new ImportDiscogsCollectionJob($user->id, $import->id, 12, $collection->id))
        ->handle(app(DiscogsService::class));

    expect($import->fresh()->status)->toBe('failed');
    expect(CollectionVinyl::where('collection_id', $collection->id)->count())->toBe(2);
});

test('an error on a later Discogs page cannot remove records missing from earlier pages', function () {
    [$user, $collection, $import, $firstVinyl, $secondVinyl] = discogsSafetyImport();
    $firstPage = [
        'pagination' => ['items' => 2, 'pages' => 2],
        'releases' => [['basic_information' => ['id' => 123, 'title' => 'Premier disque']]],
    ];

    Http::fakeSequence('https://api.discogs.com/*')
        ->push($firstPage)
        ->push($firstPage)
        ->push(['message' => 'rate limit'], 429);

    (new ImportDiscogsCollectionJob($user->id, $import->id, 12, $collection->id))
        ->handle(app(DiscogsService::class));

    expect($import->fresh()->status)->toBe('failed');
    $this->assertDatabaseHas('collection_vinyls', ['collection_id' => $collection->id, 'vinyl_id' => $firstVinyl->id]);
    $this->assertDatabaseHas('collection_vinyls', ['collection_id' => $collection->id, 'vinyl_id' => $secondVinyl->id]);
});

test('an empty Discogs folder leaves the local collection intact', function () {
    [$user, $collection, $import] = discogsSafetyImport();
    Http::fake(['https://api.discogs.com/*' => Http::response([
        'pagination' => ['items' => 0, 'pages' => 0],
        'releases' => [],
    ])]);

    (new ImportDiscogsCollectionJob($user->id, $import->id, 12, $collection->id))
        ->handle(app(DiscogsService::class));

    expect($import->fresh()->status)->toBe('completed');
    expect(CollectionVinyl::where('collection_id', $collection->id)->count())->toBe(2);
});

test('a successful complete sync removes only missing Discogs records and updates the count', function () {
    [$user, $collection, $import, $firstVinyl, $secondVinyl] = discogsSafetyImport();
    $page = [
        'pagination' => ['items' => 1, 'pages' => 1],
        'releases' => [['basic_information' => ['id' => 123, 'title' => 'Premier disque']]],
    ];
    Http::fake(['https://api.discogs.com/*' => Http::response($page)]);

    (new ImportDiscogsCollectionJob($user->id, $import->id, 12, $collection->id))
        ->handle(app(DiscogsService::class));

    expect($import->fresh()->status)->toBe('completed');
    expect($import->fresh()->removed_items)->toBe(1);
    $this->assertDatabaseHas('collection_vinyls', ['collection_id' => $collection->id, 'vinyl_id' => $firstVinyl->id]);
    $this->assertDatabaseMissing('collection_vinyls', ['collection_id' => $collection->id, 'vinyl_id' => $secondVinyl->id]);
    expect($user->fresh()->vinyl_count)->toBe(1);
});
