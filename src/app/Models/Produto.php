<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Produto das cotações de exportação (produtos). */
class Produto extends Model
{
    protected $table = 'produtos';

    public $timestamps = false;

    protected $guarded = [];
}
