<?php

namespace App\Filament\Resources\Users\Actions;

use App\Models\User;
use App\Services\Auth\UserAccountService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The admin "Delete" for user accounts (table row, bulk and edit page). Goes through the same
 * UserAccountService::delete() as "delete account" in the apps, so the account is processed by
 * ProcessAccountDeletionJob exactly like a self-service deletion.
 */
class DeleteAccountActions
{
    public static function make(): Action
    {
        return Action::make('deleteAccount')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete account')
            ->modalDescription('Same as deleting the account from the app: the user is logged out, emailed (if they have an email), and their profile, vehicle, documents, wallet, addresses, contacts and devices are removed. Trips, transactions and ratings are kept. Their phone, email and plate number can then be used by a new account.')
            ->modalSubmitActionLabel('Delete account')
            ->schema([self::reasonField()])
            ->visible(fn (User $record): bool => ! $record->trashed()
                && $record->status !== 'requested_delete'
                && Gate::allows('delete', $record))
            ->action(function (User $record, array $data, UserAccountService $userAccountService, Action $action): void {
                $deleteRequests = $userAccountService->bulkDelete([$record->id], $data['reason'] ?? null);

                if ($deleteRequests->isEmpty()) {
                    Notification::make()
                        ->title('Unable to delete user')
                        ->body('This user has an active trip. Please complete or cancel it before deleting the account.')
                        ->danger()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title('Account deletion requested')
                    ->success()
                    ->send();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('deleteAccounts')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete accounts')
            ->modalDescription('Same as each user deleting their account from the app. Users with an active trip are skipped.')
            ->modalSubmitActionLabel('Delete accounts')
            ->schema([self::reasonField()])
            ->visible(fn (): bool => Gate::allows('deleteAny', User::class))
            ->action(function (Collection $records, array $data, UserAccountService $userAccountService): void {
                $userIds = $records->modelKeys();

                $deleteRequests = $userAccountService->bulkDelete($userIds, $data['reason'] ?? null);

                $skipped = $records->count() - $deleteRequests->count();

                Notification::make()
                    ->title($skipped > 0
                        ? "Deletion requested, {$skipped} skipped (active trip or already deleted)"
                        : 'Account deletion requested')
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('Reason (optional)')
            ->maxLength(1000)
            ->rows(2);
    }
}
