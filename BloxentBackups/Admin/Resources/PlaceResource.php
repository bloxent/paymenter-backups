<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Admin\Resources;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Paymenter\Extensions\Others\BloxentBackups\Models\Place;
use Paymenter\Extensions\Others\BloxentBackups\Refused;
use Throwable;

class PlaceResource extends Resource
{
    private const array SECRET = ['password', 'private'];

    protected static ?string $model = Place::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-map-pin-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Backups';

    protected static ?string $modelLabel = 'place';

    protected static ?string $slug = 'bloxent-backups-places';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        $is = fn (string ...$kinds) => fn (Get $get): bool => in_array($get('kind'), $kinds, true);
        $kept = fn (string $field) => fn (?Place $record): ?string => filled($record?->config[$field] ?? null) ? 'Kept. Empty leaves it as it is.' : null;

        return $schema->columns(1)->components([
            TextInput::make('name')->label('Name')->required()->maxLength(100),
            Select::make('kind')->label('Kind')->options(Place::KINDS)->default('s3')->required()->live()->selectablePlaceholder(false),
            TextInput::make('config.address')->label('Address')->required()->maxLength(300)->placeholder(fn (Get $get): string => ['s3' => 'https://s3.eu-central-1.example.com', 'dav' => 'https://cloud.example.com/remote.php/dav/files/you'][$get('kind')] ?? 'backup.example.com'),
            TextInput::make('config.port')->label('Port')->numeric()->placeholder('22')->visible($is('sftp')),
            TextInput::make('config.bucket')->label('Bucket')->required()->maxLength(100)->visible($is('s3')),
            TextInput::make('config.region')->label('Region')->maxLength(60)->placeholder('us-east-1')->visible($is('s3')),
            TextInput::make('config.user')->label(fn (Get $get): string => $get('kind') === 's3' ? 'Access key' : 'Name')->required()->maxLength(200),
            TextInput::make('config.password')->label(fn (Get $get): string => $get('kind') === 's3' ? 'Secret key' : 'Password')->password()->maxLength(300)->helperText($kept('password')),
            Textarea::make('config.private')->label('Private key instead of a password')->rows(3)->maxLength(8000)->visible($is('sftp'))->helperText($kept('private')),
            TextInput::make('config.folder')->label('Folder')->maxLength(300)->placeholder('shop'),
            TextInput::make('config.print')->label('Fingerprint of the server')->maxLength(80)->placeholder('Is remembered the first time')->visible($is('sftp')),
            Toggle::make('config.inside')->label('It is in my own network')->default(false),
            Toggle::make('is_active')->label('On')->default(true),
        ]);
    }

    /** What was typed, with the secrets that were left empty as they were. */
    private static function kept(Place $place, array $data): array
    {
        foreach (self::SECRET as $one) {
            if (blank($data['config'][$one] ?? null) && filled($place->config[$one] ?? null)) {
                $data['config'][$one] = $place->config[$one];
            }
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table->emptyStateHeading('Backups are only on this machine')->emptyStateDescription('If it breaks, they are gone with it. Add a place somewhere else; everything is encrypted before it leaves.')
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->description(fn (Place $record): string => (string) ($record->config['address'] ?? '')),
                TextColumn::make('kind')->label('Kind')->formatStateUsing(fn (string $state): string => ['s3' => 'S3', 'dav' => 'WebDAV', 'sftp' => 'SFTP'][$state] ?? $state),
                TextColumn::make('problem')->label('State')->state(fn (Place $record): string => $record->problem ?? 'Fine')->wrap(),
                ToggleColumn::make('is_active')->label('On')->disabled(fn (Place $record): bool => ! auth()->user()?->can('update', $record)),
            ])
            ->recordActions([
                Action::make('try')->label('Try it')->authorize('update')->action(function (Place $record): void {
                    try {
                        $record->store()->try();
                        $record->update(['problem' => null]);
                        Notification::make()->title('A file went there and came back')->success()->send();
                    } catch (Throwable $e) {
                        $e instanceof Refused || report($e);
                        Notification::make()->title($e instanceof Refused ? $e->getMessage() : 'It did not work.')->danger()->send();
                    }
                }),
                // Secrets never go back into the browser.
                EditAction::make()->mutateRecordDataUsing(fn (array $data, Place $record): array => ['config' => array_diff_key($record->config, array_flip(self::SECRET))] + $data)->mutateDataUsing(fn (array $data, Place $record): array => self::kept($record, $data)),
                DeleteAction::make()->modalDescription('The files that are there stay there.'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => PlaceResource\Pages\ManagePlaces::route('/')];
    }
}
