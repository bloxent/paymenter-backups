<?php

namespace Paymenter\Extensions\Others\BloxentBackups\Models;

use Illuminate\Database\Eloquent\Model;
use Paymenter\Extensions\Others\BloxentBackups\Places\Dav;
use Paymenter\Extensions\Others\BloxentBackups\Places\S3;
use Paymenter\Extensions\Others\BloxentBackups\Places\Sftp;
use Paymenter\Extensions\Others\BloxentBackups\Places\Store;

/** A place away from the shop where copies go. */
class Place extends Model
{
    public const array KINDS = ['s3' => 'S3 storage (Backblaze, Hetzner, Cloudflare, Wasabi, MinIO, Amazon)', 'dav' => 'WebDAV (Nextcloud, storage boxes)', 'sftp' => 'SFTP, a server of your own'];

    protected $table = 'ext_bloxent_backups_places';

    protected $guarded = ['id'];

    protected $casts = ['config' => 'encrypted:array', 'is_active' => 'boolean'];

    protected $hidden = ['config'];

    public function store(): Store
    {
        return match ($this->kind) {
            's3' => new S3($this),
            'dav' => new Dav($this),
            default => new Sftp($this),
        };
    }
}
