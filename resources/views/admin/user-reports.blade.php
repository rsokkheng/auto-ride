@extends('admin.layout')
@section('title', 'User Reports')
@section('page-title', 'User Reports')

@section('content')
@php
    $rc = ['harassment'=>'danger','inappropriate'=>'warning','spam'=>'secondary','safety'=>'danger','fraud'=>'dark','other'=>'info'];
    $sc = ['open'=>'warning','actioned'=>'success','dismissed'=>'secondary'];
@endphp

<p class="text-muted">Reports sent from the app's chat, trips and ratings. Review every open report within 24 hours.</p>

<ul class="nav nav-tabs mb-3">
    @foreach(['open' => 'Open', 'actioned' => 'Actioned', 'dismissed' => 'Dismissed', 'all' => 'All'] as $key => $label)
        <li class="nav-item">
            <a class="nav-link {{ $status === $key ? 'active' : '' }}" href="{{ route('admin.user-reports', ['status' => $key]) }}">
                {{ $label }}
                @if($key !== 'all')<span class="badge badge-{{ $sc[$key] }}">{{ $counts[$key] ?? 0 }}</span>@endif
            </a>
        </li>
    @endforeach
</ul>

<div class="card">
    <div class="card-body table-responsive p-0">
        <table class="table table-hover mb-0">
            <thead>
                <tr><th>#</th><th>Reported user</th><th>Reported by</th><th>Reason</th><th>Where</th><th>Message / details</th><th>Status</th><th>Date</th><th></th></tr>
            </thead>
            <tbody>
                @forelse($reports as $r)
                <tr>
                    <td>{{ $r->id }}</td>
                    <td>
                        {{ $r->reportedUser?->name ?? '—' }}
                        @if($r->reportedUser?->suspended_at)<span class="badge badge-danger">Suspended</span>@endif
                        <div class="small text-muted">{{ $r->reportedUser?->role }}</div>
                    </td>
                    <td>{{ $r->reporter?->name ?? '—' }}</td>
                    <td><span class="badge badge-{{ $rc[$r->reason] ?? 'secondary' }}">{{ ucfirst($r->reason) }}</span></td>
                    <td class="small">{{ str_replace('_', ' ', $r->context) }} {{ $r->context_id ? '#' . $r->context_id : '' }}</td>
                    <td class="small">{{ \Illuminate\Support\Str::limit($r->message_text ?: $r->details, 60) }}</td>
                    <td><span class="badge badge-{{ $sc[$r->status] ?? 'secondary' }}">{{ ucfirst($r->status) }}</span></td>
                    <td class="small">{{ $r->created_at->timezone('Asia/Phnom_Penh')->format('Y-m-d H:i') }}</td>
                    <td><a href="{{ route('admin.user-reports.show', $r) }}" class="btn btn-xs btn-primary"><i class="fas fa-eye"></i></a></td>
                </tr>
                @empty
                <tr><td colspan="9" class="text-center text-muted py-4">No reports.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer clearfix">{{ $reports->links() }}</div>
</div>
@endsection
