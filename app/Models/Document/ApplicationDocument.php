<?php

namespace App\Models\Document;

use App\Models\ApiModel;

class ApplicationDocument extends ApiModel
{
    protected $table = 'application_documents';
    public $timestamps = false;

    protected $casts = [
        'uploaded_at' => 'datetime',
    ];
}

