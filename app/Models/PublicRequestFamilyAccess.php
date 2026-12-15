<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PublicRequestFamilyAccess extends Model
{
    protected $table = 'public_request_family_access';

    protected $hidden = ['account_email_hash'];
}
