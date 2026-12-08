<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PullRequestImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The images agents put in a pull request's description: uploaded once to the
 * address upload-image signed, then shown to anyone who has the image's own,
 * such as the host's image proxy.
 */
class PullRequestImageController extends Controller
{
    public function upload(Request $request, string $key): JsonResponse
    {
        $image = PullRequestImage::query()->where('key', $key)->first() ?? abort(404);

        if ($image->isUploaded()) {
            abort(409, 'This image is uploaded already: ask upload-image for a new address.');
        }

        // Before the body is read: a larger one is not wanted.
        if ((int) $request->header('Content-Length') > PullRequestImage::MAX_BYTES) {
            abort(413, 'An image can be at most '.(PullRequestImage::MAX_BYTES / 1024 / 1024).' MB.');
        }

        $contents = $request->getContent();

        if (strlen($contents) > PullRequestImage::MAX_BYTES) {
            abort(413, 'An image can be at most '.(PullRequestImage::MAX_BYTES / 1024 / 1024).' MB.');
        }

        $size = $contents === '' ? false : @getimagesizefromstring($contents);

        if ($size === false || ! in_array($size[2], PullRequestImage::TYPES, true)) {
            abort(422, 'Only a PNG, JPEG, GIF or WebP image is taken.');
        }

        $image->keep($contents, $size);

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
        $alt = trim(str_replace(['[', ']', "\n", "\r"], ' ', pathinfo($image->name, PATHINFO_FILENAME))) ?: 'image';

        return "![{$alt}]({$image->url()})";
    }
}
