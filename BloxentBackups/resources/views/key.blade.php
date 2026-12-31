<div style="display: grid; gap: 1rem">
    @if ($key)
        <p>Write it on paper or into your password manager, and never only on this machine. Without it nobody can open the backups, and we cannot either.</p>
        <code style="display: grid; grid-template-columns: repeat(3, max-content); gap: .5rem 1.25rem; font-size: 1.05rem; user-select: all">@foreach (explode('-', $key) as $at => $part)<span>{{ $part }}{{ $loop->last ? '' : '-' }}</span>@endforeach</code>
    @else <p>Please begin again and type your password.</p> @endif
</div>
