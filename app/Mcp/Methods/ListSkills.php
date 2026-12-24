<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Skills\SkillCatalog;
use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * skills/list of the MCP skills extension: every skill in one page.
 */
class ListSkills implements Method
{
    public function __construct(protected SkillCatalog $catalog) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, [
            'resultType' => 'complete',
            'skills' => $this->catalog->entries(),
            'ttlMs' => SkillCatalog::TTL_MS,
            'cacheScope' => CacheScope::Public->value,
        ]);
    }
}
