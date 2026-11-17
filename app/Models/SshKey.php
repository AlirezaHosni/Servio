<?php

namespace App\Models;

use Database\Factories\SshKeyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SshKey extends Model
{
    /** @use HasFactory<SshKeyFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'private_key',
        'public_key',
        'fingerprint',
    ];

    /**
     * Never included in toArray()/toJson(): a second safety net in case a whole
     * model is ever passed to Inertia by mistake. The first net is ->only([...]).
     */
    protected $hidden = [
        'private_key',
    ];

    protected function casts(): array
    {
        return [
            // Encrypted with APP_KEY (AES-256) when saved, decrypted when read.
            // In the DB you only see "eyJpdiI6..." gibberish.
            // ⚠ Lose APP_KEY = every stored key becomes unreadable.
            'private_key' => 'encrypted',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }
}
