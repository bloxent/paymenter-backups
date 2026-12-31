<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Models;

use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Others\BloxentBackups\Make;

/** One backup. */
class Run extends Model
{
    public const array STATES = ['waiting' => 'Begins within a minute', 'busy' => 'Is being made', 'good' => 'Whole and checked', 'failed' => 'Did not work', 'bad' => 'Damaged'];

    protected $table = 'ext_bloxent_backups_runs';

    protected $guarded = ['id'];

    protected $casts = ['at' => 'array', 'checked_at' => 'datetime', 'look' => 'boolean', 'here' => 'boolean'];

    public function path(): string
    {
        return Make::folder().'/'.basename($this->name);
    }

    public function isHere(): bool
    {
        return $this->here && is_file($this->path());
    }
}
