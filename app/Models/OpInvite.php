<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['op_id', 'user_id', 'invited_by', 'status'])]
class OpInvite extends Model
{
    public const PENDING = 'pending';

    public const DECLINED = 'declined';

    /** How many unanswered invitations one op may have out at once. */
    public const MAX_PENDING = 25;

    public function op(): BelongsTo
    {
        return $this->belongsTo(Op::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** Drop the "you're invited" alert once there is nothing left to answer. */
    public function clearAlert(): void
    {
        Notification::where('user_id', $this->user_id)->where('op_id', $this->op_id)->where('type', 'invite')->delete();
    }
}
