<?php

namespace Database\Factories;

use App\Models\SecurityAudit;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SecurityAudit>
 */
class SecurityAuditFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'title' => 'Uploaded files read from any path',
            'prompt' => 'An uploaded file can point at any path on the server. Check that every upload is validated with the file rule before it is stored or read.',
        ];
    }
}
