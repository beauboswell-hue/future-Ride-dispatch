<?php

namespace App\Models;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One A2A booking request from a partner agent. `id` is the A2A taskId.
 *
 * @property string      $id
 * @property string|null $context_id
 * @property string      $caller_name
 * @property string      $status
 * @property string|null $fleetbase_order_uuid
 * @property array       $request_payload
 * @property string|null $status_message
 * @property int|null    $quoted_amount_cents
 */
class A2ATask extends Model
{
    use HasUuids;

    public const SUBMITTED      = 'submitted';
    public const WORKING        = 'working';
    public const INPUT_REQUIRED = 'input-required';
    public const COMPLETED      = 'completed';
    public const CANCELED       = 'canceled';
    public const REJECTED       = 'rejected';
    public const FAILED         = 'failed';

    /** States after which the task never changes again (A2A "terminal" states). */
    public const TERMINAL = [self::COMPLETED, self::CANCELED, self::REJECTED, self::FAILED];

    /** Our stored status → A2A v1.0 TaskState. */
    public const A2A_STATES = [
        self::SUBMITTED      => 'TASK_STATE_SUBMITTED',
        self::WORKING        => 'TASK_STATE_WORKING',
        self::INPUT_REQUIRED => 'TASK_STATE_INPUT_REQUIRED',
        self::COMPLETED      => 'TASK_STATE_COMPLETED',
        self::CANCELED       => 'TASK_STATE_CANCELED',
        self::REJECTED       => 'TASK_STATE_REJECTED',
        self::FAILED         => 'TASK_STATE_FAILED',
    ];

    protected $table = 'a2a_tasks';

    protected $fillable = [
        'id', 'context_id', 'caller_name', 'status', 'fleetbase_order_uuid',
        'request_payload', 'status_message', 'quoted_amount_cents',
    ];

    protected $casts = [
        'request_payload'     => 'array',
        'quoted_amount_cents' => 'integer',
    ];

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'fleetbase_order_uuid', 'uuid');
    }
}
