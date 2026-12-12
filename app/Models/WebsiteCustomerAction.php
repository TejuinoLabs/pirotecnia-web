<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteCustomerAction extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'request_id' => 'integer', 'client_id' => 'integer', 'event_id' => 'integer', 'payload' => 'encrypted:array'];
    }
}
