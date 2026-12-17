<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Actions\DeleteAccountActions;
use App\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * Only the app-equivalent delete: Filament's plain delete/force delete/restore skipped the
     * deletion flow (no token revocation, no cleanup, phone/email/plate left taken).
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAccountActions::make()
                ->after(fn () => $this->redirect(static::getResource()::getUrl('index'))),
        ];
    }
}
