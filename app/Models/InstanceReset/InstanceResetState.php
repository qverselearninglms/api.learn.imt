<?php

namespace App\Models\InstanceReset;

use App\Models\ApiModel;

class InstanceResetState extends ApiModel
{
    protected $table = 'instance_reset_state';
    public $timestamps = true;
    protected $casts = ['locked' => 'boolean', 'locked_at' => 'datetime'];

    public static function singleton(): self
    {
        /** @var self $row */
        $row = static::query()->lockForUpdate()->find(1);

        // Fail closed if the seed row is ever missing (a bad migration) —
        // treat the instance as locked, never as unlocked-by-default.
        return $row ?? new self(['id' => 1, 'locked' => true]);
    }
}
