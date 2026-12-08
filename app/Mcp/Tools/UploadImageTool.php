<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\PullRequestImage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description(<<<'TXT'
    Gives an address to upload an image to, for a pull request's description, such as a screenshot of the change: neither Bitbucket nor GitHub takes an image by its API. Run the `curl` command it returns, within 15 minutes: its answer is JSON with the image's `url` and the `markdown` to put in the description you write for `create-pull-request` or `update-pull-request`.

    A PNG, JPEG, GIF or WebP image of at most 8 MB is taken. The address is made from the file: the same file uploaded again gets the same one, and another file its own, so the command can be run for each image, and again when an image does not show. Anyone who has the image's address can open it, also for a private repository, as the host shows it without signing in: show nothing in it that should not leave the team, such as a client's data or a secret.
    TXT)]
class UploadImageTool extends ReviewTool
{
    protected string $name = 'upload-image';

    public function handle(Request $request): Response|ResponseFactory
    {
        $request->validate([
            'repository' => ['required', 'string', 'max:500'],
            'tenant' => ['nullable', 'string', 'max:255'],
            'connection' => ['nullable', 'integer', 'min:1'],
            'path' => ['required', 'string', 'max:1000'],
        ]);

        return $this->answer(function () use ($request): array {
            $path = (string) $request->get('path');
            $name = basename(str_replace('\\', '/', $path)) ?: 'image';
            $url = PullRequestImage::uploadUrl($this->user($request), $this->repositoryToAuthor($request), mb_substr($name, 0, 255));

            return [
                // -f fails on a refusal without its reason: --fail-with-body prints the reason too.
                'command' => 'curl -sS --fail-with-body --globoff -T '.escapeshellarg($path).' '.escapeshellarg($url),
                'expires_in_minutes' => PullRequestImage::UPLOAD_MINUTES,
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->repositorySchema($schema),
            'path' => $schema->string()->description('The image file on your machine, as `curl` will read it, such as screenshots/export.png. Its name becomes the image\'s alt text.')->required(),
        ];
    }
}
