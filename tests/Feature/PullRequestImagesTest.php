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

    $this->png = function (int $width = 20): string {
        ob_start();
        imagepng(imagecreatetruecolor($width, 10));

        return (string) ob_get_clean();
    };

    $this->put = fn (string $url, string $body): TestResponse => $this->call('PUT', $url, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'CONTENT_LENGTH' => (string) strlen($body)], $body);
    $this->address = fn (?User $user = null, string $name = 'export.png'): string => PullRequestImage::uploadUrl($user ?? $this->member, $this->repository, $name);
    $this->bucket = fn (string $name, array $settings = []) => config(['review.cloudflare.disk' => 'r2', 'filesystems.disks.r2' => $settings + [
        'driver' => 's3', 'key' => 'key-id', 'secret' => 'secret', 'bucket' => $name, 'endpoint' => 'https://account.r2.cloudflarestorage.com', 'region' => 'auto',
    ]]);
});

it('hands a member a command that uploads an image, and answers with the address and markdown that show it', function () {
    Storage::fake();

    AgentServer::actingAs($this->member)
        ->tool(UploadImageTool::class, ['repository' => 'acme/shop', 'path' => 'screenshots/export [final].png'])
        ->assertOk()
        ->assertStructuredContentPaths(['expires_in_minutes' => 15])
        // Brackets are a range to curl unless it is told otherwise; a refusal prints its reason.
        ->assertSee("curl -sS --fail-with-body --globoff -T 'screenshots/export [final].png' '".url('api/pull-request-images').'?');

    $uploaded = ($this->put)(($this->address)(name: 'export [final].png'), ($this->png)())->assertCreated();

    $image = PullRequestImage::query()->sole();
    expect($image->only(['user_id', 'tenant_id', 'repository', 'name', 'mime_type', 'size']))->toBe([
        'user_id' => $this->member->id,
        'tenant_id' => $this->repository->tenant_id,
        'repository' => 'acme/shop',
        'name' => 'export [final].png',
        'mime_type' => 'image/png',
        'size' => strlen(($this->png)()),
    ]);
    $url = url("api/pull-request-images/{$image->key}");
    $uploaded->assertExactJson(['url' => $url, 'markdown' => "![export final]({$url})"]);
    Storage::assertExists("pull-request-images/{$this->repository->tenant_id}/{$image->key}.png");

    // Shown to anyone with the address, as the host's image proxy fetches it without signing in.
    $shown = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    expect($shown->getContent())->toBe(($this->png)());
});

it('gives the same file the same address, and another file its own', function () {
    Storage::fake();

    $first = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');
    $again = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');
    $other = ($this->put)(($this->address)(), ($this->png)(30))->assertCreated()->json('url');

    expect($again)->toBe($first)
        ->and($other)->not->toBe($first)
        ->and(PullRequestImage::query()->count())->toBe(2)
        // The address of an image once shown keeps showing it.
        ->and($this->get($first)->getContent())->toBe(($this->png)());
});

it('gives the same file of another tenant an address of its own', function () {
    Storage::fake();
    $other = Repository::factory()->create(['workspace' => 'acme', 'slug' => 'site']);
    $this->member->tenants()->attach($other->tenant);

    $ours = ($this->put)(($this->address)(), ($this->png)())->json('url');
    $theirs = ($this->put)(PullRequestImage::uploadUrl($this->member, $other, 'export.png'), ($this->png)())->json('url');

    expect($theirs)->not->toBe($ours);
});

it('keeps the image in the Cloudflare bucket once the platform settings give all it needs', function () {
    ($this->bucket)('review-central');
    Storage::fake('r2');
    Storage::fake();

    ($this->put)(($this->address)(), ($this->png)())->assertCreated();

    $image = PullRequestImage::query()->sole();
    expect($image->only(['disk', 'bucket']))->toBe(['disk' => 'r2', 'bucket' => 'review-central']);
    Storage::disk('r2')->assertExists($image->path);
    Storage::assertMissing($image->path);

    // Still found there when the bucket is taken out of the settings later.
    config(['filesystems.disks.r2.key' => null]);
    expect($this->get($image->url())->assertOk()->getContent())->toBe(($this->png)());
});

it('keeps an image on the default disk while the bucket lacks a setting', function () {
    ($this->bucket)('review-central', ['secret' => null]);
    Storage::fake('r2');
    Storage::fake();

    ($this->put)(($this->address)(), ($this->png)())->assertCreated();

    $image = PullRequestImage::query()->sole();
    Storage::assertExists($image->path);
    Storage::disk('r2')->assertMissing($image->path);
});

it('reads an image from the bucket it went to after the settings name another one', function () {
    ($this->bucket)('old-bucket');
    $old = Storage::build(['driver' => 'local', 'root' => storage_path('framework/testing/disks/old-bucket')]);
    Storage::set('r2', $old);
    ($this->put)(($this->address)(), ($this->png)())->assertCreated();
    $image = PullRequestImage::query()->sole();

    ($this->bucket)('new-bucket');
    Storage::fake('r2');
    Storage::partialMock()->shouldReceive('build')
        ->withArgs(fn (array $settings): bool => $settings['bucket'] === 'old-bucket')
        ->once()
        ->andReturn($old);

    expect($this->get($image->url())->assertOk()->getContent())->toBe(($this->png)());

    $old->deleteDirectory(PullRequestImage::FOLDER);
});

it('keeps showing an image after the colleague who uploaded it is removed, and takes no upload from them after', function () {
    Storage::fake();
    $url = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');
    $kept = ($this->address)();

    $this->member->delete();

    $this->get($url)->assertOk();
    expect(PullRequestImage::query()->sole()->user_id)->toBeNull();
    ($this->put)($kept, ($this->png)(30))->assertForbidden();
});

it('takes no upload from someone who left the tenant since', function () {
    Storage::fake();
    $kept = ($this->address)();

    $this->member->tenants()->detach($this->repository->tenant);

    ($this->put)($kept, ($this->png)())->assertForbidden();
    expect(PullRequestImage::query()->count())->toBe(0);
});

it('refuses an address for a repository the user cannot reach', function () {
    AgentServer::actingAs(User::factory()->create())
        ->tool(UploadImageTool::class, ['repository' => 'acme/shop', 'path' => 'shot.png'])
        ->assertHasErrors();
});

it('takes an upload only at an address signed and not expired yet', function () {
    Storage::fake();

    ($this->put)(url('api/pull-request-images?'.http_build_query(['user' => $this->member->id, 'tenant' => $this->repository->tenant_id, 'repository' => 'acme/shop', 'name' => 'x.png'])), ($this->png)())->assertForbidden();

    $signed = ($this->address)();
    $this->travel(PullRequestImage::UPLOAD_MINUTES + 1)->minutes();
    ($this->put)($signed, ($this->png)())->assertForbidden();

    expect(PullRequestImage::query()->count())->toBe(0);
});

it('takes only a PNG, JPEG, GIF or WebP image', function (string $body) {
    Storage::fake();

    ($this->put)(($this->address)(), $body)
        ->assertUnprocessable()
        ->assertJson(['message' => 'Only a PNG, JPEG, GIF or WebP image is taken.']);

    expect(PullRequestImage::query()->count())->toBe(0);
})->with([
    'an SVG, which can run script' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
    'a page' => '<html><script>alert(1)</script></html>',
    'nothing' => '',
]);

it('takes a whole image of each kind, and none cut off on its way', function (Closure $draw, bool $cut) {
    Storage::fake();
    ob_start();
    $draw(imagecreatetruecolor(20, 10));
    $file = (string) ob_get_clean();

    ($this->put)(($this->address)(), $cut ? substr($file, 0, -20) : $file)
        ->assertStatus($cut ? 422 : 201);
})->with([
    'a PNG' => [fn ($image) => imagepng($image), false],
    'a JPEG' => [fn ($image) => imagejpeg($image), false],
    'a GIF' => [fn ($image) => imagegif($image), false],
    'a WebP' => [fn ($image) => imagewebp($image), false],
    'a PNG cut off' => [fn ($image) => imagepng($image), true],
    'a JPEG cut off' => [fn ($image) => imagejpeg($image), true],
    'a WebP cut off' => [fn ($image) => imagewebp($image), true],
]);

it('takes no PNG cut off where a PNG kept inside one of its chunks ends', function () {
    Storage::fake();
    $png = ($this->png)();
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    // The signature and the header of the outer image, then a private chunk holding a whole PNG,
    // cut off where that one ends: before the chunk's checksum and the outer image's data.
    $cut = substr(substr($png, 0, 33).$chunk('prVt', $png), 0, -4);

    ($this->put)(($this->address)(), $cut)->assertStatus(422);
});

it('takes a whole JPEG with bytes after its end marker', function () {
    Storage::fake();
    ob_start();
    imagejpeg(imagecreatetruecolor(20, 10));
    $jpeg = (string) ob_get_clean();

    ($this->put)(($this->address)(), $jpeg.str_repeat("\0", 100))->assertCreated();
});

it('takes a JPEG with a fill byte before a restart marker in its image data', function () {
    Storage::fake();
    ob_start();
    imagejpeg(imagecreatetruecolor(20, 10));
    $jpeg = (string) ob_get_clean();
    // Image data starts after the start-of-scan segment; a padded restart goes in it, followed by more data.
    $scan = strpos($jpeg, "\xFF\xDA");
    $data = $scan + 2 + unpack('n', substr($jpeg, $scan + 2, 2))[1];
    $padded = substr($jpeg, 0, $data)."\x12\xFF\xFF\xD0\x34".substr($jpeg, $data);

    ($this->put)(($this->address)(), $padded)->assertCreated();
});

it('writes the file of a kept image again when it went missing', function () {
    Storage::fake();
    $url = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');
    $image = PullRequestImage::query()->sole();
    Storage::delete($image->path);

    expect(($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url'))->toBe($url)
        ->and($this->get($url)->assertOk()->getContent())->toBe(($this->png)())
        // Written whole under another name first, and nothing of that left behind.
        ->and(Storage::allFiles())->toBe([$image->path]);
});

it('leaves no file behind when its record could not be made, as when the tenant was removed meanwhile', function () {
    Storage::fake();
    $tenant = $this->repository->tenant;
    $tenant->delete();

    expect(PullRequestImage::keep($tenant, $this->member, 'acme/shop', 'export.png', ($this->png)(), IMAGETYPE_PNG))->toBeNull()
        ->and(Storage::allFiles())->toBe([]);
});

it('records the file of an upload whose tenant was removed meanwhile for the night, when the disk would not remove it', function () {
    $disk = Mockery::mock(Storage::fake());
    $disk->shouldReceive('delete')->andReturn(false);
    Storage::set('local', $disk);
    $tenant = $this->repository->tenant;
    $tenant->delete();

    expect(PullRequestImage::keep($tenant, $this->member, 'acme/shop', 'export.png', ($this->png)(), IMAGETYPE_PNG))->toBeNull()
        ->and(PullRequestImage::query()->sole()->tenant_id)->toBeNull();
});

it('writes nothing again for an image of a removed tenant', function () {
    Storage::fake();
    ($this->put)(($this->address)(), ($this->png)())->assertCreated();
    $image = PullRequestImage::query()->sole();
    Storage::delete($image->path);
    $image->forceFill(['tenant_id' => null])->save();

    expect(PullRequestImage::keep($this->repository->tenant, $this->member, 'acme/shop', 'export.png', ($this->png)(), IMAGETYPE_PNG))->toBeNull();
    Storage::assertMissing($image->path);
});

it('refuses an image larger than 8 MB', function () {
    Storage::fake();

    ($this->put)(($this->address)(), ($this->png)().str_repeat("\0", PullRequestImage::MAX_BYTES))->assertStatus(413);

    expect(PullRequestImage::query()->count())->toBe(0);
});

it('records nothing when the disk did not take the file, so the same upload can be done again', function () {
    $full = storage_path('framework/testing/not-a-folder');
    file_put_contents($full, '');
    config(['filesystems.disks.local' => ['driver' => 'local', 'root' => $full, 'throw' => false]]);

    ($this->put)(($this->address)(), ($this->png)())->assertServiceUnavailable();
    expect(PullRequestImage::query()->count())->toBe(0);

    Storage::fake();
    ($this->put)(($this->address)(), ($this->png)())->assertCreated();

    unlink($full);
});

it('keeps image views out of the count of sign-in attempts', function () {
    Storage::fake();
    $url = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');

    foreach (range(1, 10) as $attempt) {
        $this->post(route('sign-in.code.check'));
    }
    $this->post(route('sign-in.code.check'))->assertTooManyRequests();

    $this->get($url)->assertOk();
});

it('stops showing the images of a removed tenant, and removes their files at night', function () {
    Storage::fake();
    $url = ($this->put)(($this->address)(), ($this->png)())->assertCreated()->json('url');
    $image = PullRequestImage::query()->sole();
    $kept = PullRequestImage::factory()->create();

    $this->repository->tenant->delete();

    $this->get($url)->assertNotFound();
    Storage::assertExists($image->path);

    $this->artisan('model:prune', ['--model' => [PullRequestImage::class]])->assertSuccessful();

    Storage::assertMissing($image->path);
    expect(PullRequestImage::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('keeps the record of a removed tenant\'s image whose file the disk did not remove, for the next night', function () {
    $image = PullRequestImage::factory()->create(['tenant_id' => null]);
    $disk = Mockery::mock(Storage::fake());
    $disk->shouldReceive('delete')->andReturn(false);
    $disk->shouldReceive('exists')->andReturn(true);
    Storage::set('local', $disk);

    $this->artisan('model:prune', ['--model' => [PullRequestImage::class]])->assertSuccessful();

    expect($image->fresh())->not->toBeNull();
});
