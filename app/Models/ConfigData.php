<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Storefront configuration (table config_data, owned by this admin). `data` is read raw so malformed JSON is shown,
 * not hidden. Rows are added and edited by ConfigDataController and never deleted.
 */
class ConfigData extends Model
{
    protected $table = 'config_data';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['modified_at' => 'datetime'];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(AdminUser::class, 'modified_by');
    }
}
