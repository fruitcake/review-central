<?php

declare(strict_types=1);

namespace App\Mcp\Skills;

use Illuminate\Support\Str;
use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Resource;

/**
 * One file of an agent skill, read by its `skill://` address. Its text is the
 * one the skill's listing hashed, so the bytes match the digest a client holds.
 */
class SkillFile extends Resource
{
    public function __construct(string $uri, protected string $text)
    {
        $this->uri = $uri;
        $this->name = Str::after($uri, 'skill://');
        $this->title = $this->name;
        $this->description = 'A file of the agent skill '.Str::before($this->name, '/').'.';
        $this->mimeType = str_ends_with($uri, '.md') ? 'text/markdown' : 'text/plain';
    }

    public function handle(): Response
    {
        return Response::text($this->text);
    }

    public function cacheable(): Cacheable
    {
        return new Cacheable(SkillCatalog::TTL_MS, CacheScope::Public);
    }
}
