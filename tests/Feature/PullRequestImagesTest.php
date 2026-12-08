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

    $this->put = fn (string $url, string $body): TestResponse => $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $body);
});

it('hands a member an address to upload an image to, and the markdown that shows it', function () {
    Storage::fake();

    $answer = AgentServer::actingAs($this->member)
        ->tool(UploadImageTool::class, ['repository' => 'acme/shop', 'path' => 'screenshots/export button.png'])
        ->assertOk();

    $image = PullRequestImage::query()->sole();
    expect($image->only(['user_id', 'tenant_id', 'repository', 'name', 'path']))->toBe([
        'user_id' => $this->member->id,
        'tenant_id' => $this->repository->tenant_id,
        'repository' => 'acme/shop',
        'name' => 'export button.png',
        'path' => null,
    ]);

    $url = url("api/pull-request-images/{$image->key}");
    $answer->assertStructuredContentPaths(['url' => $url, 'markdown' => "![export button]({$url})", 'expires_in_minutes' => 15])
        ->assertSee("curl -fsS -T 'screenshots/export button.png' '{$url}?expires=");

    // Not shown before the file is there.
    $this->get($url)->assertNotFound();

    ($this->put)($image->uploadUrl(), $this->png)
        ->assertCreated()
        ->assertExactJson(['url' => $url, 'markdown' => "![export button]({$url})"]);

    Storage::assertExists("pull-request-images/{$image->key}.png");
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

it('keeps the image in the Cloudflare bucket once the platform settings give one', function () {
    config(['review.cloudflare.disk' => 'r2', 'filesystems.disks.r2.key' => 'key-id', 'filesystems.disks.r2.bucket' => 'review-central']);
    Storage::fake('r2');
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png)->assertCreated();

    Storage::disk('r2')->assertExists("pull-request-images/{$image->key}.png");
    Storage::assertMissing("pull-request-images/{$image->key}.png");

    // Still found there when the bucket is taken out of the settings later.
    config(['filesystems.disks.r2.key' => null]);
    expect($this->get($image->url())->assertOk()->getContent())->toBe($this->png);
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

it('takes only a PNG, JPEG, GIF or WebP image', function (string $body) {
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $body)
        ->assertUnprocessable()
        ->assertJson(['message' => 'Only a PNG, JPEG, GIF or WebP image is taken.']);

    expect($image->refresh()->isUploaded())->toBeFalse();
})->with([
    'an SVG, which can run script' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
    'a page' => '<html><script>alert(1)</script></html>',
    'nothing' => '',
]);

it('refuses an image larger than 10 MB', function () {
    Storage::fake();
    $image = PullRequestImage::factory()->create();

    ($this->put)($image->uploadUrl(), $this->png.str_repeat("\0", PullRequestImage::MAX_BYTES))->assertStatus(413);

    expect($image->refresh()->isUploaded())->toBeFalse();
});

it('prunes the images never uploaded to after a day, and keeps the ones uploaded', function () {
    Storage::fake();
    $pending = PullRequestImage::factory()->create(['created_at' => now()->subDay()->subMinute()]);
    $recent = PullRequestImage::factory()->create();
    $uploaded = PullRequestImage::factory()->create(['created_at' => now()->subMonth()]);
    $uploaded->keep($this->png, getimagesizefromstring($this->png));

    $this->artisan('model:prune', ['--model' => [PullRequestImage::class]])->assertSuccessful();

    expect(PullRequestImage::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $uploaded->id]);
});
