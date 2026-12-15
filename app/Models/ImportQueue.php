<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportQueue extends Model
{
    protected $table = 'import_queue';

    protected $guarded = ['id'];

    protected $casts = [
        'product_data' => 'array',
        'processed_at' => 'datetime',
    ];
}
