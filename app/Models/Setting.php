<?php

namespace App\Models;

use App\Support\AppCache;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    public static function get($key, $default = null)
    {
        return AppCache::setting((string) $key, $default);
    }

    public static function set($key, $value)
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
        AppCache::forgetSettings();
    }
}

