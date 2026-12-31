<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Admin\Resources;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Number;
use Paymenter\Extensions\Others\BloxentBackups\Key;
use Paymenter\Extensions\Others\BloxentBackups\Make;
use Paymenter\Extensions\Others\BloxentBackups\Models\Place;
use Paymenter\Extensions\Others\BloxentBackups\Models\Run;

class RunResource extends Resource
{
    protected static ?string $model = Run::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-archive-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Backups';

    protected static ?string $modelLabel = 'backup';

    protected static ?string $slug = 'bloxent-backups';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        return Key::isKept() && ! in_array(Run::latest('id')->value('state'), ['failed', 'bad'], true) ? null : '!';
    }

    public static function table(Table $table): Table
    {
        $may = fn (Run $record): bool => (bool) auth()->user()?->can('update', $record);

        return $table->defaultSort('id', 'desc')->poll('10s')->emptyStateHeading('No backup yet')->emptyStateDescription('Press "Make one now", or wait for the hour in the settings.')
            ->columns([
                TextColumn::make('created_at')->label('Made')->dateTime()->sortable()->description(fn (Run $record): string => $record->name),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state): string => Run::STATES[$state] ?? $state)->description(fn (Run $record): ?string => $record->problem ?? $record->step ?? ($record->checked_at ? 'Read to its end '.$record->checked_at->diffForHumans() : null)),
                TextColumn::make('size')->label('Size')->formatStateUsing(fn (int $state): string => Number::fileSize($state, 1))->placeholder('')->description(fn (Run $record): ?string => $record->rows ? Number::format($record->rows).' rows, '.Number::format($record->files).' files' : null),
                TextColumn::make('where')->label('Where')->state(fn (Run $record): array => [...($record->isHere() ? ['Here'] : []), ...array_map(fn (int $id): string => once(fn () => Place::pluck('name', 'id'))[$id] ?? 'A place that is gone', array_keys($record->at ?? []))])->listWithLineBreaks()->placeholder('Nowhere'),
            ])
            ->recordActions([
                Action::make('get')->label('Download')->visible(fn (Run $record): bool => $may($record) && $record->isHere())->url(fn (Run $record): string => route('bxbackups.file', $record->id)),
                Action::make('look')->label('Check')->visible(fn (Run $record): bool => $may($record) && $record->isHere() && in_array($record->state, ['good', 'bad'], true))->action(function (Run $record): void {
                    $record->update(['look' => true]);
                    Notification::make()->title('It is read to its end within a minute')->success()->send();
                }),
                \Filament\Actions\ActionGroup::make([
                Action::make('back')->label('Way back')->visible(fn (Run $record): bool => $may($record) && $record->state === 'good')->modalHeading('Bring the shop back')->modalContent(fn (Run $record) => view('bxbackups::back', ['run' => $record]))->modalSubmitAction(false),
                Action::make('away')->label('Delete')->color('danger')->visible(fn (Run $record): bool => $may($record) && ! in_array($record->state, ['busy', 'waiting'], true))->requiresConfirmation()->modalDescription('Here and at all places. This cannot be undone.')->action(fn (Run $record) => Make::forget($record)),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => RunResource\Pages\ManageRuns::route('/')];
    }
}
