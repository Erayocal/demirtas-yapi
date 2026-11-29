<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 1 [unit] = factor_num / factor_den [ürünün temel birimi] */
class ProductUnit extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
}
