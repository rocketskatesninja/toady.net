<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesOpAccess;
use App\Models\Op;
use App\Models\OpInvite;
use App\Models\User;
use App\Support\Notifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Invitations by callsign. Operators send and cancel them; only the invited agent can see or answer one. */
class OpInviteController extends Controller
{
    use AuthorizesOpAccess;

    public function store(Request $request, Op $op): RedirectResponse
    {
        $this->requireOperative($op, $request->user());
        $data = $request->validate(['callsign' => ['required', 'string', 'max:15']]);

        $user = User::whereRaw('lower(callsign) = ?', [mb_strtolower(trim($data['callsign']))])
            ->whereNotNull('email_verified_at')->whereNull('suspended_at')->first();

        // One answer for "no such agent" and "doesn't take invitations", so the profile switch isn't revealed.
        $unavailable = 'No agent with that callsign can be invited.';
        if (! $user) {
            $this->refuse($unavailable);
        }
        if ($op->roleFor($user) !== null) {
            $this->refuse("{$user->callsign} is already on this op.");
        }
        if ($op->isBanned($user)) {
            $this->refuse("{$user->callsign} is banned from this op — unban them first.");
        }
        if (! $user->accepts_invites) {
            $this->refuse($unavailable);
        }
        if ($earlier = $op->invites()->where('user_id', $user->id)->first()) {
            $this->refuse($earlier->status === OpInvite::DECLINED
                ? "{$user->callsign} declined this op. They can still join with the link."
                : "{$user->callsign} is already invited.");
        }
        if ($op->invites()->where('status', OpInvite::PENDING)->count() >= OpInvite::MAX_PENDING) {
            $this->refuse('Too many invitations are waiting for an answer — cancel some first.');
        }

        $invite = $op->invites()->create(['user_id' => $user->id, 'invited_by' => $request->user()->id]);
        Notifier::send($user, 'invite', "Op invite · {$op->name}", "{$request->user()->callsign} invited you.", "/invites/{$invite->id}", $op->id);

        return back()->with('success', "Invited {$user->callsign}.");
    }

    /** Operator withdraws a pending invitation. A declined one stays, or cancel-and-resend would undo the "no". */
    public function destroy(Request $request, Op $op, OpInvite $invite): RedirectResponse
    {
        $this->requireOperative($op, $request->user());
        abort_unless($invite->op_id === $op->id && $invite->status === OpInvite::PENDING, 404);

        $invite->clearAlert();
        $invite->delete();

        return back()->with('success', 'Invitation cancelled.');
    }

    public function show(Request $request, OpInvite $invite): Response
    {
        $this->requireMine($request, $invite);

        return Inertia::render('Ops/Join', [
            'invite' => $invite->id,
            'name' => $invite->op->name,
            'owner' => $invite->inviter?->callsign ?? $invite->op->owner->callsign,
        ]);
    }

    public function accept(Request $request, OpInvite $invite): RedirectResponse
    {
        $this->requireMine($request, $invite);
        $op = $invite->op;

        if ($op->isBanned($request->user())) {
            $invite->clearAlert();
            $invite->delete();

            return redirect()->route('dashboard')->with('error', 'You are banned from this op.');
        }
        $op->addAgent($request->user()); // also removes the invitation and its alert

        return redirect()->route('ops.show', $op)->with('success', "Joined “{$op->name}”.");
    }

    public function decline(Request $request, OpInvite $invite): RedirectResponse
    {
        $this->requireMine($request, $invite);

        $invite->clearAlert();
        $invite->update(['status' => OpInvite::DECLINED]);

        return redirect()->route('dashboard')->with('success', 'Invitation declined.');
    }

    private function requireMine(Request $request, OpInvite $invite): void
    {
        abort_unless($invite->user_id === $request->user()->id && $invite->status === OpInvite::PENDING, 404);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['callsign' => $message]);
    }
}
