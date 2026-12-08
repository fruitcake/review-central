<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PullRequestImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The images agents put in a pull request's description: uploaded once to the
 * address upload-image signed, then shown to anyone who has the image's own,
 * such as the host's image proxy.
 */
class PullRequestImageController extends Controller
{
    public function upload(Request $request, string $key): JsonResponse
    {
        $tooLarge = 'An image can be at most '.(PullRequestImage::MAX_BYTES / 1024 / 1024).' MB.';

        // Before the body is read: a larger one is not wanted.
        if ((int) $request->header('Content-Length') > PullRequestImage::MAX_BYTES) {
            abort(413, $tooLarge);
        }

        $contents = $request->getContent();

        if (strlen($contents) > PullRequestImage::MAX_BYTES) {
            abort(413, $tooLarge);
        }

        $type = PullRequestImage::imageType($contents) ?? abort(422, 'Only a whole PNG, JPEG, GIF or WebP image is taken.');

        // One upload at a time per image, until its file is kept: two at once
        // would both find it empty, and the last would replace what the first showed.
        $image = DB::transaction(function () use ($key, $contents, $type): PullRequestImage {
            $image = PullRequestImage::query()->where('key', $key)->lockForUpdate()->first() ?? abort(404);

            if ($image->isUploaded()) {
                abort(409, 'This image is uploaded already: ask upload-image for a new address.');
            }

            if (! $image->keep($contents, $type)) {
                abort(503, 'The image could not be stored: try the same address again in a moment.');
            }

            return $image;
        });

        return response()->json(['url' => $image->url(), 'markdown' => self::markdown($image)], 201);
    }

    public function show(string $key): Response
    {
        $image = PullRequestImage::query()->where('key', $key)->whereNotNull('path')->first() ?? abort(404);
        $contents = $image->contents() ?? abort(404);

        return response($contents, 200, [
            'Content-Type' => (string) $image->mime_type,
            // An image, never a page: nothing in it runs on this site.
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // The file behind an address never changes.
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * The image as markdown, to put in the description as it is.
     */
    public static function markdown(PullRequestImage $image): string
    {
        $alt = trim((string) preg_replace('/[\s\[\]]+/', ' ', pathinfo($image->name, PATHINFO_FILENAME))) ?: 'image';

        return "![{$alt}]({$image->url()})";
    }
}
