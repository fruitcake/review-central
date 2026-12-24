<?php

declare(strict_types=1);

namespace App\Mcp\Methods;

use App\Mcp\Skills\SkillCatalog;
use Laravel\Mcp\Enums\CacheScope;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * skills/get of the MCP skills extension: one skill's entry by the address of its
 * SKILL.md, with the digests of its files as they are now.
 */
class GetSkill implements Method
{
    public function __construct(protected SkillCatalog $catalog) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $uri = $request->get('uri');
        $skill = is_string($uri) ? $this->catalog->find($uri) : null;

        if ($skill === null) {
            throw new JsonRpcException('No skill has this address.', ErrorCode::INVALID_PARAMS->value, $request->id, is_string($uri) ? ['uri' => $uri] : null);
        }

        return JsonRpcResponse::result($request->id, [
            'resultType' => 'complete',
            'skill' => $skill,
            'ttlMs' => SkillCatalog::TTL_MS,
            'cacheScope' => CacheScope::Public->value,
        ]);
    }
}
