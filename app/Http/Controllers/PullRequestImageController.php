<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PullRequestImage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The images agents put in a pull request's description: uploaded to the
 * address upload-image signed, then shown to anyone who has the image's own,
 * such as the host's image proxy.
 */
class PullRequestImageController extends Controller
{
    public function upload(Request $request): JsonResponse
    {
        // From the signed address only: a body of the request is not signed.
        $signed = fn (string $key): string => is_string($value = $request->query($key)) ? $value : '';

        // Someone removed since, or no longer in the tenant, uploads nothing with an address they kept.
        $user = User::query()->find((int) $signed('user')) ?? abort(403, 'This address is no longer yours to upload to.');
        $tenant = ($user->is_admin ? Tenant::query() : $user->tenants())->whereKey((int) $signed('tenant'))->first()
            ?? abort(403, 'This address is no longer yours to upload to.');

        $tooLarge = 'An image can be at most '.(PullRequestImage::MAX_BYTES / 1024 / 1024).' MB.';

        // Before the body is read: a larger one is not wanted.
        if ((int) $request->header('Content-Length') > PullRequestImage::MAX_BYTES) {
            abort(413, $tooLarge);
        }

        $contents = $request->getContent();

        if (strlen($contents) > PullRequestImage::MAX_BYTES) {
            abort(413, $tooLarge);
        }

        $type = PullRequestImage::imageType($contents) ?? abort(422, 'Only a PNG, JPEG, GIF or WebP image is taken.');

        $image = PullRequestImage::keep($tenant, $user, $signed('repository'), $signed('name') ?: 'image', $contents, $type)
            ?? abort(503, 'The image could not be stored: try again in a moment.');

        return response()->json(['url' => $image->url(), 'markdown' => $image->markdown()], 201);
    }

    public function show(string $key): Response
    {
        $image = PullRequestImage::query()->where('key', $key)->whereNotNull('tenant_id')->first() ?? abort(404);
        $contents = $image->contents() ?? abort(404);

        return response($contents, 200, [
            'Content-Type' => $image->mime_type,
            // An image, never a page: nothing in it runs on this site.
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // The file behind an address never changes.
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
