<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Article extends Model
{
    protected $fillable = [
        'source_url',
        'title',
        'summary',
        'content_html',
        'content_text',
        'updated',
        'references',
        'original_id'
    ];

    protected $casts = [
        'updated' => 'boolean',
        'references' => 'array'
    ];

    public function original(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'original_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(Article::class, 'original_id');
    }
}
