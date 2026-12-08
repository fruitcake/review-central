<?php

use App\Mcp\Servers\AgentServer;
use App\Mcp\Tools\UploadImageTool;
use App\Models\PullRequestImage;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->repository = Repository::factory()->create(['workspace' => 'acme', 'slug' => 'shop']);
    $this->member = User::factory()->create();
    $this->member->tenants()->attach($this->repository->tenant);

    $canvas = imagecreatetruecolor(20, 10);
    ob_start();
    imagepng($canvas);
    $this->png = (string) ob_get_clean();

    $this->put = fn (string $url, string $body): TestResponse => $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'CONTENT_LENGTH' => (string) strlen($body)], $body);
    $this->bucket = fn (string $name, array $settings = []) => config(['review.cloudflare.disk' => 'r2', 'filesystems.disks.r2' => $settings + [
        'driver' => 's3', 'key' => 'key-id', 'secret' => 'secret', 'bucket' => $name, 'endpoint' => 'https://account.r2.cloudflarestorage.com', 'region' => 'auto',
    ]]);
});

it('hands a member an address to upload an image to, and the markdown that shows it', function () {
    Storage::fake();

    $answer = AgentServer::actingAs($this->member)
        ->tool(UploadImageTool::class, ['repository' => 'acme/shop', 'path' => 'screenshots/export [final].png'])
        ->assertOk();

    $image = PullRequestImage::query()->sole();
    expect($image->only(['user_id', 'tenant_id', 'repository', 'name', 'path']))->toBe([
        'user_id' => $this->member->id,
        'tenant_id' => $this->repository->tenant_id,
        'repository' => 'acme/shop',
        'name' => 'export [final].png',
        'path' => null,
    ]);

    $url = url("api/pull-request-images/{$image->key}");
    $answer->assertStructuredContentPaths(['url' => $url, 'markdown' => "![export final]({$url})", 'expires_in_minutes' => 15])
        // Brackets are a range to curl unless it is told otherwise.
        ->assertSee("curl -fsS --globoff -T 'screenshots/export [final].png' '{$url}?expires=");

    // Not shown before the file is there.
    $this->get($url)->assertNotFound();

    ($this->put)($image->uploadUrl(), $this->png)
        ->assertCreated()
        ->assertExactJson(['url' => $url, 'markdown' => "![export final]({$url})"]);

    Storage::assertExists("pull-request-images/{$this->repository->tenant_id}/{$image->key}.png");
    expect($image->refresh()->only(['mime_type', 'size']))->toBe(['mime_type' => 'image/png', 'size' => strlen($this->png)]);

    // Shown to anyone with the address, as the host's image proxy fetches it without signing in.
    $shown = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    expect($shown->getContent())->toBe($this->png);

    // Once: an address put in a description keeps showing the same image.
    ($this->put)($image->uploadUrl(), $this->png)->assertConflict();
});

it('keeps the image in the Cloudflare bucket once the platform settings give all it needs', function () {
    ($this->bucket)('review-central');
    Storage::fake('r2');
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    expect($image->refresh()->only(['disk', 'bucket']))->toBe(['disk' => 'r2', 'bucket' => 'review-central']);
    Storage::disk('r2')->assertExists((string) $image->path);
    Storage::assertMissing((string) $image->path);

    // Still found there when the bucket is taken out of the settings later.
    config(['filesystems.disks.r2.key' => null]);
    expect($this->get($image->url())->assertOk()->getContent())->toBe($this->png);
});

it('keeps an image on the default disk while the bucket lacks a setting', function () {
    ($this->bucket)('review-central', ['secret' => null]);
    Storage::fake('r2');
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    Storage::assertExists((string) $image->refresh()->path);
    Storage::disk('r2')->assertMissing((string) $image->path);
});

it('reads an image from the bucket it went to after the settings name another one', function () {
    ($this->bucket)('old-bucket');
    $old = Storage::build(['driver' => 'local', 'root' => storage_path('framework/testing/disks/old-bucket')]);
    Storage::set('r2', $old);
    $image = PullRequestImage::factory()->create();
    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    ($this->bucket)('new-bucket');
    Storage::fake('r2');
    Storage::partialMock()->shouldReceive('build')
        ->withArgs(fn (array $settings): bool => $settings['bucket'] === 'old-bucket')
        ->once()
        ->andReturn($old);

    expect($this->get($image->url())->assertOk()->getContent())->toBe($this->png);

    $old->deleteDirectory(PullRequestImage::FOLDER);
});

it('keeps showing an image after the colleague who uploaded it is removed', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create(['user_id' => $this->member->id]);
    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    $this->member->delete();

    $this->get($image->url())->assertOk();
    expect($image->refresh()->user_id)->toBeNull();
});

it('removes the files of a tenant that is removed', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create();
    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();
    $path = (string) $image->refresh()->path;

    $image->tenant->delete();

    Storage::assertMissing($path);
    expect(PullRequestImage::query()->count())->toBe(0);
});

it('refuses an image for a repository the user cannot reach', function () {
    $outsider = User::factory()->create();

    AgentServer::actingAs($outsider)
        ->tool(UploadImageTool::class, ['repository' => 'acme/shop', 'path' => 'shot.png'])
        ->assertHasErrors();

    expect(PullRequestImage::query()->count())->toBe(0);
});

it('takes an upload only at an address signed and not expired yet', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)(url("api/pull-request-images/{$image->key}"), $this->png)->assertForbidden();

    $signed = $image->uploadUrl();
    $this->travel(PullRequestImage::UPLOAD_MINUTES + 1)->minutes();
    ($this->put)($signed, $this->png)->assertForbidden();

    expect($image->refresh()->isUploaded())->toBeFalse();
});

it('takes only a whole PNG, JPEG, GIF or WebP image, and the same address again after one that is not', function (Closure $body) {
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $body($this->png))
        ->assertUnprocessable()
        ->assertJson(['message' => 'Only a whole PNG, JPEG, GIF or WebP image is taken.']);

    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();
})->with([
    'an SVG, which can run script' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'],
    'a page' => [fn (): string => '<html><script>alert(1)</script></html>'],
    'nothing' => [fn (): string => ''],
    'a screenshot cut off halfway' => [fn (string $png): string => substr($png, 0, 60)],
]);

it('refuses an image larger than 8 MB', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png.str_repeat("\0", PullRequestImage::MAX_BYTES))
        ->assertStatus(413);

    expect($image->refresh()->isUploaded())->toBeFalse();
});

it('takes the same address again when the disk did not take the file', function () {
    $full = storage_path('framework/testing/not-a-folder');
    file_put_contents($full, '');
    config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $full, 'throw' => false]]);
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png)->assertServiceUnavailable();
    expect($image->refresh()->isUploaded())->toBeFalse();

    Storage::fake();
    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    unlink($full);
});

it('keeps image views out of the count of sign-in attempts', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create();
    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    foreach (range(1, 10) as $attempt) {
        $this->post(route('sign-in.code.check'));
    }
    $this->post(route('sign-in.code.check'))->assertTooManyRequests();

    $this->get($image->url())->assertOk();
});

it('prunes the images never uploaded to after a day, and keeps the ones uploaded', function () {
    Storage::fake();
    PullRequestImage::factory()->create(['created_at' => now()->subDay()->subMinute()]);
    $recent = PullRequestImage::factory()->create();
    $uploaded = PullRequestImage::factory()->create(['created_at' => now()->subMonth()]);
    $uploaded->keep($this->png, IMAGETYPE_PNG);

    $this->artisan('model:prune', ['--model' => [PullRequestImage::class]])->assertSuccessful();

    expect(PullRequestImage::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $uploaded->id]);
});
