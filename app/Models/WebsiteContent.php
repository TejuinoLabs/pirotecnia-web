<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteContent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'payload' => 'array', 'publication_confirmed' => 'boolean', 'published_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function publishedVersion()
    {
        return $this->belongsTo(WebsiteRevision::class, 'published_version_id');
    }

    public function versions()
    {
        return $this->hasMany(WebsiteRevision::class, 'content_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
