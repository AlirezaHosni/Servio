<?php

namespace App\Models;

use App\Enums\SiteStatus;
use App\Recipes\ProvisionServer;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One website on one server. Where things live on the server:
 *
 *   /home/servio/<domain>/                 the site's folder (deploys go here, part C)
 *   /home/servio/<domain>/<web_directory>  what nginx serves (Laravel: public)
 *   /etc/nginx/sites-available/<domain>    its nginx config, enabled by a symlink
 */
class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory;

    protected $fillable = [
        'domain',
        'web_directory',
    ];

    protected $attributes = [
        'status' => 'creating',
        'type' => 'native',
        'web_directory' => 'public',
    ];

    protected function casts(): array
    {
        return [
            'status' => SiteStatus::class,
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** The latest create/delete task. */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function path(): string
    {
        return '/home/'.ProvisionServer::SITE_USER.'/'.$this->domain;
    }

    public function webRoot(): string
    {
        return $this->path().'/'.$this->web_directory;
    }
}
