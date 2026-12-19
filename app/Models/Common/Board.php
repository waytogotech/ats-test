<?php

namespace App\Models\Common;

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Board extends Model
{
    use HasFactory;
    protected $table ="ats_master_boards";

    protected $fillable = ['name'];
    
}
