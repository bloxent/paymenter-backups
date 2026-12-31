<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Extension;
use App\Helpers\ExtensionHelper;
use Illuminate\Console\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Paymenter\Extensions\Others\BloxentBackups\Console\Backup;
use Paymenter\Extensions\Others\BloxentBackups\Console\Restore;
use Paymenter\Extensions\Others\BloxentBackups\Models\Place;
use Paymenter\Extensions\Others\BloxentBackups\Models\Run;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

#[ExtensionMeta(
    name: 'Backups',
    description: 'The whole shop in one encrypted file: database and files, read back after every backup, sent away, and brought back with one command.',
    version: '1.0.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-backups',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48cmVjdCB4PSIxMCIgeT0iMTYiIHdpZHRoPSIxMDgiIGhlaWdodD0iMzIiIHJ4PSIxMSIgZmlsbD0iI0YyQUI2MiIvPjxyZWN0IHg9IjUwIiB5PSIyOCIgd2lkdGg9IjI4IiBoZWlnaHQ9IjgiIHJ4PSI0IiBmaWxsPSIjRkZEOEFFIi8+PHBhdGggZD0iTTE4IDU0SDExMFYxMDFhMTMgMTMgMCAwIDEtMTMgMTNIMzFhMTMgMTMgMCAwIDEtMTMtMTNaIiBmaWxsPSIjOEU4N0UwIi8+PHBhdGggZD0iTTY0IDEwMFY3Mk01MCA4NEw2NCA3MEw3OCA4NCIgc3Ryb2tlPSIjRUFFNkZDIiBzdHJva2Utd2lkdGg9IjkiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCIgZmlsbD0ibm9uZSIvPjwvc3ZnPg==',
)]
class BloxentBackups extends Extension
{
    private const string PATH = 'extensions/Others/BloxentBackups/database/migrations';

    public function getConfig($values = []): array
    {
        return [
            ['name' => 'every', 'type' => 'select', 'label' => 'How often', 'default' => '24', 'required' => true, 'options' => ['0' => 'Only by hand', '6' => 'Every 6 hours', '12' => 'Every 12 hours', '24' => 'Every day', '168' => 'Every Monday']],
            ['name' => 'hour', 'type' => 'number', 'label' => 'At this hour', 'default' => 4, 'required' => true, 'validation' => 'integer|min:0|max:23'],
            ['name' => 'keep', 'type' => 'number', 'label' => 'Keep the newest', 'default' => 7, 'required' => true, 'validation' => 'integer|min:1|max:365'],
            ['name' => 'months', 'type' => 'number', 'label' => 'And the last one of so many months', 'default' => 3, 'required' => true, 'validation' => 'integer|min:0|max:36'],
            ['name' => 'code', 'type' => 'checkbox', 'label' => 'Extensions and themes too', 'default' => true, 'required' => false],
            ['name' => 'mail', 'type' => 'email', 'label' => 'Write to this address when one does not work', 'required' => false],
            ['name' => 'folder', 'type' => 'text', 'label' => 'Another folder on this machine', 'placeholder' => '/mnt/backups', 'required' => false, 'description' => 'Empty: storage/app/bxbackups. Never one that the web server shows.'],
        ];
    }

    public function boot(): void
    {
        foreach (['every', 'hour', 'keep', 'months', 'code', 'mail', 'folder'] as $key) {
            Make::$is[$key] = $this->config($key);
        }
        View::addNamespace('bxbackups', __DIR__.'/resources/views');
        foreach ([Run::class, Place::class] as $one) {
            Gate::policy($one, BackupsPolicy::class);
        }
        Event::listen('permissions', fn (): array => ['admin.bxbackups.view' => 'See the backups', 'admin.bxbackups.update' => 'Make, download and delete backups, and see their key']);
        Route::middleware(['web', 'auth', 'throttle:20,1'])->get('/admin/bloxent-backups/file/{run}', function (int $run): BinaryFileResponse {
            abort_unless(auth()->user()?->hasPermission('admin.bxbackups.update'), 403);
            $run = Run::findOrFail($run);
            abort_unless($run->isHere(), 404);

            return response()->download($run->path(), basename($run->name), ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store']);
        })->name('bxbackups.file');
        Application::starting(fn (Application $all) => $all->resolveCommands([Backup::class, Restore::class]));
        if (app()->runningInConsole()) {
            Schedule::command('bloxent:backup --due')->name('bxbackups')->everyMinute()->when(fn (): bool => Make::due())->withoutOverlapping(600)->onOneServer()->runInBackground();
        }
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    /** The files stay where they are, but without the key nobody can open them. It has to be written down before. */
    public function uninstalled(): void
    {
        ExtensionHelper::rollbackMigrations(self::PATH);
    }
}
