<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IikoWebhookSubscription extends Model
{
    protected $fillable = ['organization_id', 'auth_token_hash'];
    protected $hidden = ['auth_token_hash'];
}
