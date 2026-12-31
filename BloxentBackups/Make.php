<?php

namespace Paymenter\Extensions\Others\BloxentBackups;

use FilesystemIterator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Paymenter\Extensions\Others\BloxentBackups\Models\Place;
use Paymenter\Extensions\Others\BloxentBackups\Models\Run;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/** Makes a backup, reads it back to its end, sends it away and clears old ones. */
class Make
{
    /** @var array<string, mixed> */
    public static array $is = [];

    /** Folders in storage/app that are not worth saving. */
    private const array NOT = ['bxbackups', 'livewire-tmp', 'temp', 'tmp'];

    public static function folder(): string
    {
        $to = trim((string) (self::$is['folder'] ?? ''));
        $folder = $to !== '' && str_starts_with($to, '/') ? rtrim($to, '/') : storage_path('app/bxbackups');
        File::ensureDirectoryExists($folder, 0700);

        return $folder;
    }

    public static function begin(string $by): Run
    {
        return Run::create(['name' => 'shop-'.now()->format('Y-m-d-His').'-'.Str::lower(Str::random(5)).'.bxb', 'state' => 'waiting', 'by' => $by]);
    }

    /** The last moment at which one should have been made. */
    public static function slot(): ?Carbon
    {
        $every = (int) (self::$is['every'] ?? 24);
        if (! in_array($every, [6, 12, 24, 168], true)) {
            return null;
        }
        $at = min(23, max(0, (int) (self::$is['hour'] ?? 4)));
        $slot = now()->startOfDay()->addHours($at);
        if ($every === 168) {
            $slot = $slot->startOfWeek()->addHours($at);
        } elseif ($every < 24) {
            $slot->subDay();
            while ($slot->copy()->addHours($every)->isPast()) {
                $slot->addHours($every);
            }
        }

        return $slot->isFuture() ? $slot->subHours($every) : $slot;
    }

    public static function due(): bool
    {
        // One that has said nothing for a quarter of an hour was stopped from outside.
        Run::where('state', 'busy')->where('updated_at', '<', now()->subMinutes(15))->get()->each(function (Run $run): void {
            $run->update(['state' => 'failed', 'problem' => 'It was stopped before its end.']);
            File::delete($run->path().'.part');
            self::tell($run);
        });
        if (Run::where('state', 'busy')->exists()) {
            return false;
        }
        if (Run::where('state', 'waiting')->exists() || Run::where('look', true)->exists() || self::late()) {
            return true;
        }

        return self::slotIsOpen();
    }

    private static function slotIsOpen(): bool
    {
        if (! $slot = self::slot()) {
            return false;
        }
        $since = Run::where('created_at', '>=', $slot)->get();

        // Three tries, half an hour apart.
        return ! $since->contains('state', 'good') && ($since->isEmpty() || ($since->count() < 3 && $since->max('created_at')->lt(now()->subMinutes(30))));
    }

    /** Places that did not get the newest backup are asked again every hour. @return list<Place> */
    private static function late(): array
    {
        $new = Run::where(['state' => 'good', 'here' => true])->latest('id')->first();

        return $new ? Place::where('is_active', true)->whereNotNull('problem')->where('updated_at', '<', now()->subHour())->get()->reject(fn (Place $one): bool => isset($new->at[$one->id]))->all() : [];
    }

    /** What the clock calls. */
    public static function work(): void
    {
        if ($late = self::late()) {
            $new = Run::where(['state' => 'good', 'here' => true])->latest('id')->first();
            $new->isHere() && self::send($new, self::beat($new), $late);
        }
        foreach (Run::where('look', true)->get() as $run) {
            self::look($run);
        }
        if ($run = Run::where('state', 'waiting')->oldest('id')->first()) {
            self::run($run);
        } elseif (self::slotIsOpen()) {
            self::run(self::begin('clock'));
        }
    }

    public static function look(Run $run): void
    {
        try {
            $run->isHere() || throw new Refused('It is no longer in the shop.');
            Unpack::check($run->path(), Key::now(), self::beat($run));
            $run->update(['look' => false, 'state' => 'good', 'checked_at' => now(), 'problem' => null]);
        } catch (Refused $why) {
            $run->update(['look' => false, 'state' => $run->isHere() ? 'bad' : $run->state, 'problem' => $why->getMessage()]);
            $run->state === 'bad' && self::tell($run);
        }
    }

    /** Says every few seconds that it still lives. */
    private static function beat(Run $run): callable
    {
        $last = 0;

        return function (?string $step = null) use ($run, &$last): void {
            if (time() - $last >= 5) {
                $last = time();
                Run::whereKey($run->id)->update(['updated_at' => now()] + ($step === null ? [] : ['step' => mb_substr($step, 0, 120)]));
            }
        };
    }

    public static function run(Run $run): void
    {
        // Two clocks at the same minute: only one gets it.
        if (! Run::whereKey($run->id)->where('state', 'waiting')->update(['state' => 'busy', 'updated_at' => now()])) {
            return;
        }
        $run->refresh();
        set_time_limit(0);
        $part = $run->path().'.part';
        $beat = self::beat($run);
        try {
            $about = self::pack($part, Key::now(), $beat);
            $beat('Is read back');
            Unpack::check($part, Key::now(), $beat);
            rename($part, $run->path()) || throw new Refused('The folder for backups cannot be written to.');
            // The steps were written past this copy of the row.
            $run->refresh();
            $run->update(['state' => 'good', 'here' => true, 'step' => null, 'problem' => null, 'checked_at' => now(), 'size' => filesize($run->path()), 'sum' => hash_file('sha256', $run->path()), 'tables' => count($about['tables']), 'rows' => array_sum($about['tables']), 'files' => $about['files']]);
        } catch (Throwable $e) {
            File::delete($part);
            $e instanceof Refused || report($e);
            $run->refresh();
            $run->update(['state' => 'failed', 'step' => null, 'problem' => $e instanceof Refused ? $e->getMessage() : 'It broke off. The reason stands in the log of the shop.']);
            self::tell($run);

            return;
        }
        self::send($run, $beat);
        self::clear();
    }

    /** @return array{tables: array<string, int>, files: int} */
    public static function pack(string $path, string $key, ?callable $beat = null): array
    {
        $beat ??= fn () => null;
        $db = Dump::connection();
        $pack = new Pack($path, $key);
        $pack->text('about.json', json_encode(['format' => 1, 'made' => now()->toIso8601String(), 'shop' => config('app.url'), 'paymenter' => (string) config('app.version'), 'database' => $db->getServerVersion(), 'php' => PHP_VERSION], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $tables = Dump::write($db, function (string $name, string $sql) use ($pack, $beat): void {
            $beat(substr($name, 15, -4));
            $pack->text($name, $sql);
        });
        DB::purge('bxbackups');
        $files = 0;
        foreach (self::files() as $name => $from) {
            $beat('Files');
            $files += (int) $pack->file($name, $from);
        }
        $pack->text('end.json', json_encode(['tables' => $tables, 'files' => $files]));
        $pack->close();

        return ['tables' => $tables, 'files' => $files];
    }

    /** @return iterable<string, string> name in the backup => path */
    public static function files(): iterable
    {
        if (is_file(base_path('.env'))) {
            yield 'files/.env' => base_path('.env');
        }
        foreach (glob(storage_path('oauth-*.key')) ?: [] as $one) {
            yield 'files/storage/'.basename($one) => $one;
        }
        $own = realpath(self::folder());
        $from = ['storage/app' => storage_path('app')] + ((self::$is['code'] ?? true) ? ['extensions' => base_path('extensions'), 'themes' => base_path('themes')] : []);
        foreach ($from as $name => $folder) {
            if (! is_dir($folder)) {
                continue;
            }
            // Links are not followed: they could lead anywhere, or in a circle.
            $all = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), function ($one) use ($name, $folder, $own): bool {
                return ! $one->isLink() && $one->isReadable() && $one->getRealPath() !== $own && ! ($one->isDir() && (in_array($one->getFilename(), ['node_modules', '.git'], true) || ($name === 'storage/app' && $one->getPath() === $folder && in_array($one->getFilename(), self::NOT, true))));
            }), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($all as $one) {
                if ($one->isFile()) {
                    yield "files/$name/".str_replace('\\', '/', substr($one->getPathname(), strlen($folder) + 1)) => $one->getPathname();
                }
            }
        }
    }

    /** @param list<Place>|null $only */
    private static function send(Run $run, callable $beat, ?array $only = null): void
    {
        $at = $run->at ?? [];
        foreach ($only ?? Place::where('is_active', true)->get() as $place) {
            $beat("To $place->name");
            try {
                $place->store()->put($run->path(), $run->name, $beat);
                $at[$place->id] = true;
                $place->update(['problem' => null]);
            } catch (Throwable $e) {
                $e instanceof Refused || report($e);
                // One letter, not one every hour.
                $only === null && self::tell($run, $place->fill(['problem' => mb_substr($e instanceof Refused ? $e->getMessage() : 'It broke off while sending.', 0, 250)]));
                $place->save();
                $place->touch();
            }
        }
        $run->refresh();
        $run->update(['at' => $at, 'step' => null]);
    }

    /** The newest stay, and of older months the last one each. */
    public static function clear(): void
    {
        $good = Run::where('state', 'good')->orderByDesc('id')->get();
        $keep = $good->take(max(1, (int) (self::$is['keep'] ?? 7)))->pluck('id')->merge($good->groupBy(fn (Run $one): string => $one->created_at->format('Y-m'))->take(max(0, (int) (self::$is['months'] ?? 3)))->map(fn ($month) => $month->first()->id));
        foreach ($good->whereNotIn('id', $keep) as $old) {
            self::forget($old);
        }
        Run::where('state', 'failed')->where('created_at', '<', now()->subDays(30))->delete();
        // What a way back saved before it began.
        foreach (glob(self::folder().'/before-*.bxb') ?: [] as $one) {
            filemtime($one) < time() - 30 * 86400 && File::delete($one);
        }
    }

    /** Away everywhere. What a silent place still has stays in the list and is tried again next time. */
    public static function forget(Run $run): void
    {
        File::delete($run->path());
        $at = $run->at ?? [];
        foreach (array_keys($at) as $id) {
            try {
                Place::find($id)?->store()->delete($run->name);
                unset($at[$id]);
            } catch (Throwable $e) {
                $e instanceof Refused || report($e);
            }
        }
        $at === [] ? $run->delete() : $run->update(['here' => false, 'at' => $at]);
    }

    private static function tell(Run $run, ?Place $place = null): void
    {
        $to = trim((string) (self::$is['mail'] ?? ''));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $what = $place ? "The backup $run->name was made, but it did not get to $place->name.\n\n$place->problem" : "The backup $run->name did not work.\n\n$run->problem";
        try {
            Mail::raw("$what\n\n".url('/admin/bloxent-backups'), fn ($mail) => $mail->to($to)->subject(config('app.name').': '.($place ? 'a backup did not get away' : 'no backup')));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
