@extends('admin.layout')
@section('title', 'Report #' . $report->id)
@section('page-title', 'User Report #' . $report->id)

@section('content')
@foreach(['success' => 'success', 'error' => 'danger'] as $key => $tone)
    @if(session($key))
        <div class="alert alert-{{ $tone }} alert-dismissible fade show mb-3" role="alert">
            {{ session($key) }}
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
        </div>
    @endif
@endforeach

<a href="{{ route('admin.user-reports') }}" class="btn btn-sm btn-secondary mb-3"><i class="fas fa-arrow-left mr-1"></i> Back to reports</a>

@php $u = $report->reportedUser; @endphp
<div class="row">
    <div class="col-md-8">
        <div class="card">
            <div class="card-header"><h3 class="card-title mb-0">{{ ucfirst($report->reason) }} · {{ str_replace('_', ' ', $report->context) }} {{ $report->context_id ? '#' . $report->context_id : '' }}</h3></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Reported by</dt><dd class="col-sm-8">{{ $report->reporter?->name ?? '—' }} ({{ $report->reporter?->phone ?? $report->reporter?->email }})</dd>
                    <dt class="col-sm-4">Received</dt><dd class="col-sm-8">{{ $report->created_at->timezone('Asia/Phnom_Penh')->format('Y-m-d H:i') }}</dd>
                    @if($report->message_text)
                        <dt class="col-sm-4">Reported message</dt><dd class="col-sm-8"><blockquote class="mb-0">{{ $report->message_text }}</blockquote></dd>
                    @endif
                    <dt class="col-sm-4">Details</dt><dd class="col-sm-8">{{ $report->details ?: '—' }}</dd>
                    <dt class="col-sm-4">Status</dt><dd class="col-sm-8">{{ ucfirst($report->status) }} @if($report->handler) · by {{ $report->handler->name }}, {{ $report->handled_at?->timezone('Asia/Phnom_Penh')->format('Y-m-d H:i') }} @endif</dd>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title mb-0">Decision</h3></div>
            <form method="POST" action="{{ route('admin.user-reports.update', $report) }}">
                @csrf @method('PUT')
                <div class="card-body">
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" class="form-control">
                            @foreach(\App\Models\UserReport::STATUSES as $s)
                                <option value="{{ $s }}" @selected($report->status === $s)>{{ ucfirst($s) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group mb-0">
                        <label>Note</label>
                        <textarea name="admin_note" class="form-control" rows="3">{{ $report->admin_note }}</textarea>
                    </div>
                </div>
                <div class="card-footer"><button class="btn btn-primary">Save</button></div>
            </form>
        </div>

        @if($otherReports->isNotEmpty())
        <div class="card">
            <div class="card-header"><h3 class="card-title mb-0">Other reports about this user</h3></div>
            <ul class="list-group list-group-flush">
                @foreach($otherReports as $o)
                    <li class="list-group-item"><a href="{{ route('admin.user-reports.show', $o) }}">#{{ $o->id }}</a> · {{ ucfirst($o->reason) }} · {{ ucfirst($o->status) }} · {{ $o->created_at->format('Y-m-d') }} · by {{ $o->reporter?->name }}</li>
                @endforeach
            </ul>
        </div>
        @endif
    </div>

    <div class="col-md-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title mb-0">Reported user</h3></div>
            <div class="card-body">
                @if($u)
                    <p class="mb-1"><strong>{{ $u->name }}</strong> <span class="badge badge-info">{{ $u->role }}</span></p>
                    <p class="mb-1 small">{{ $u->phone }} {{ $u->email }}</p>
                    <p class="mb-3 small">Blocked by {{ $blockedBy }} user(s) · {{ $otherReports->count() + 1 }} report(s)</p>
                    @if($u->suspended_at)
                        <div class="alert alert-danger small">Suspended {{ $u->suspended_at->timezone('Asia/Phnom_Penh')->format('Y-m-d H:i') }}<br>{{ $u->suspension_reason }}</div>
                        <form method="POST" action="{{ route('admin.users.unsuspend', $u) }}">
                            @csrf
                            <button class="btn btn-outline-success btn-block">Lift suspension</button>
                        </form>
                    @elseif($u->role !== 'admin')
                        <form method="POST" action="{{ route('admin.user-reports.suspend', $report) }}" onsubmit="return confirm('Suspend {{ addslashes($u->name) }}? They are signed out and cannot sign in again.')">
                            @csrf
                            <input name="reason" class="form-control mb-2" placeholder="Reason (optional)">
                            <button class="btn btn-danger btn-block"><i class="fas fa-user-slash mr-1"></i> Suspend user</button>
                        </form>
                    @endif
                @else
                    <p class="text-muted mb-0">This account was deleted.</p>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
