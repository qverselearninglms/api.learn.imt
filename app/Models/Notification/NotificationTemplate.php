<?php

namespace App\Models\Notification;

use App\Models\ApiModel;

class NotificationTemplate extends ApiModel
{
    protected $table = 'notification_templates';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}

