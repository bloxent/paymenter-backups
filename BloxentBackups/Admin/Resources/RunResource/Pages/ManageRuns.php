<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Admin\Resources\RunResource\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Paymenter\Extensions\Others\BloxentBackups\Admin\Resources\RunResource;
use Paymenter\Extensions\Others\BloxentBackups\Key;
use Paymenter\Extensions\Others\BloxentBackups\Make;

class ManageRuns extends ManageRecords
{
    protected static string $resource = RunResource::class;

    public function getSubheading(): ?string
    {
        return Key::isKept() ? null : 'Write down the key now, outside of this machine. If the machine is gone, nobody can open the backups without it.';
    }

    protected function getHeaderActions(): array
    {
        $may = fn (): bool => (bool) auth()->user()?->hasPermission('admin.bxbackups.update');

        return [
            Action::make('key')->label(Key::isKept() ? 'The key' : 'Write down the key')->color(Key::isKept() ? 'gray' : 'warning')->visible($may)
                ->schema([TextInput::make('password')->label('Your password')->password()->required()->currentPassword()])
                ->modalSubmitActionLabel('Show it')->action(function (): void {
                    session(['bxbackups.shown' => now()->addMinutes(2)->timestamp]);
                    $this->replaceMountedAction('show');
                }),
            Action::make('now')->label('Make one now')->visible($may)->action(function (): void {
                Make::begin('hand');
                Notification::make()->title('It begins within a minute')->success()->send();
            }),
        ];
    }

    private function mayShow(): bool
    {
        return (int) session('bxbackups.shown') > now()->timestamp;
    }

    /** Shows nothing unless the action above asked for the password a moment ago. */
    public function showAction(): Action
    {
        return Action::make('show')->visible(fn (): bool => (bool) auth()->user()?->hasPermission('admin.bxbackups.update'))
            ->modalHeading('The key of your backups')->modalContent(fn () => view('bxbackups::key', ['key' => $this->mayShow() ? Key::written(Key::now()) : null]))
            ->modalSubmitActionLabel('I have written it down')->action(fn () => $this->mayShow() && Key::kept());
    }
}
