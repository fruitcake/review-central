<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\SecurityAudits\Pages;

use App\Filament\App\Resources\SecurityAudits\SecurityAuditResource;
use App\Filament\Concerns\HasWideContent;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSecurityAudits extends ListRecords
{
    use HasWideContent;

    protected static string $resource = SecurityAuditResource::class;

    public function getSubheading(): ?string
    {
        return __('Write an audit for one issue, such as a CVE, and run it on one repository or many. Each run reads the main branch for that issue alone and says whether a fix is needed; from its result, Claude can make the fix as a draft pull request.');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('New security audit'))
                ->mutateDataUsing(fn (array $data): array => $data + ['user_id' => auth()->id()])
                ->successRedirectUrl(fn ($record): string => SecurityAuditResource::getUrl('view', ['record' => $record])),
        ];
    }
}
