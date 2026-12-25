<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Reports users send from the app (chat message, trip, rating). Admins review
 * them within 24 hours: dismiss, or act, e.g. suspend the reported user.
 */
class UserReportController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status', 'open');

        $reports = UserReport::with('reporter', 'reportedUser')
            ->when(in_array($status, UserReport::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->latest()->paginate(20)->appends(['status' => $status]);

        return view('admin.user-reports', [
            'reports' => $reports,
            'status'  => $status,
            'counts'  => UserReport::selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(UserReport $report)
    {
        $report->load('reporter', 'reportedUser', 'handler');
        $reportedId = $report->reported_user_id;

        return view('admin.user-report-detail', [
            'report'       => $report,
            'otherReports' => $reportedId
                ? UserReport::with('reporter')->where('reported_user_id', $reportedId)->whereKeyNot($report->id)->latest()->take(20)->get()
                : collect(),
            'blockedBy'    => $reportedId ? UserBlock::where('blocked_id', $reportedId)->count() : 0,
        ]);
    }

    public function update(Request $request, UserReport $report)
    {
        $data = $request->validate([
            'status'     => ['required', Rule::in(UserReport::STATUSES)],
            'admin_note' => 'nullable|string|max:2000',
        ]);

        $report->update($data + [
            'handled_by' => $data['status'] === 'open' ? null : Auth::id(),
            'handled_at' => $data['status'] === 'open' ? null : now(),
        ]);

        return back()->with('success', 'Report updated.');
    }

    /** Suspend the reported user: they are signed out everywhere and can't sign in again. */
    public function suspend(Request $request, UserReport $report)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $user = $report->reportedUser;
        if (! $user || $user->role === 'admin') {
            return back()->with('error', 'This user can\'t be suspended here.');
        }

        $user->forceFill([
            'suspended_at'      => now(),
            'suspension_reason' => ($data['reason'] ?? null) ?: 'Report #' . $report->id,
            'api_token'         => null,
            'refresh_token'     => null,
            'available'         => false,
        ])->save();

        $report->update([
            'status'     => 'actioned',
            'admin_note' => trim(($report->admin_note ? $report->admin_note . "\n" : '') . 'User suspended.'),
            'handled_by' => Auth::id(),
            'handled_at' => now(),
        ]);

        return back()->with('success', "{$user->name} is suspended.");
    }

    public function unsuspend(User $user)
    {
        $user->forceFill(['suspended_at' => null, 'suspension_reason' => null])->save();

        return back()->with('success', "{$user->name} can sign in again.");
    }
}
