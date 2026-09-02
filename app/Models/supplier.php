<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class supplier extends Model
{
    use SoftDeletes;
     protected $fillable = [
        'name',
        'phno',
        'email',
        'addr',
        'company_name',
        'status'
    ];
}
