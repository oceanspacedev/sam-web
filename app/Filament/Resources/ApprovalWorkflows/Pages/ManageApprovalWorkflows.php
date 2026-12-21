<?php

namespace App\Filament\Resources\ApprovalWorkflows\Pages;

use App\Filament\Resources\ApprovalWorkflows\ApprovalWorkflowResource;
use App\Models\ApprovalWorkflow;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageApprovalWorkflows extends ManageRecords
{
    protected static string $resource = ApprovalWorkflowResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->slideOver()
                ->modalWidth('md')
                ->using(fn (array $data): ApprovalWorkflow => ApprovalWorkflowResource::save($data)),
        ];
    }
}
