<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    protected $fillable = ['user_id','action','model_type','model_id','changes','ip'];

    protected $casts = ['changes' => 'array'];

    public static function log(string $action, $model, array $changes = []): void
    {
        try {
            self::create([
                'user_id'    => auth()->id(),
                'action'     => $action,
                'model_type' => get_class($model),
                'model_id'   => $model->getKey(),
                'changes'    => $changes,
                'ip'         => request()->ip(),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('ActivityLog failed: '.$e->getMessage());
        }
    }
}
