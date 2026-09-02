<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tray extends Model
{
    use SoftDeletes;
    protected $fillable = [
        'tcolor',
        'quantity',
        'status',
    ];
    protected static function booted(): void
    {
        static::saving(function (self $tray) {
            // P1+P8: normalize tcolor to lower trimmed to prevent Red≠red duplicates
            $tray->tcolor = strtolower(trim($tray->tcolor));
            if ($tray->quantity < 0) {
                throw new \InvalidArgumentException('Tray quantity cannot be negative');
            }
        });
    }
    public function transactions()
{
    return $this->hasMany(TrayTransaction::class, 'tray_id');
}
}