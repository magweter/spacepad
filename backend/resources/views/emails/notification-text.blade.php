{{ $title ?? $greeting ?? '' }}

@foreach ($introLines as $line)
{{ $line }}

@endforeach
@foreach ($details ?? [] as $label => $value)
{{ $label }}: {{ $value }}
@endforeach
@if (! empty($details))

@endif
@if (! empty($actionText))
{{ $actionText }}: {{ $actionUrl }}

@endif
@if (! empty($secondaryAction))
{{ $secondaryAction['text'] }}: {{ $secondaryAction['url'] }}

@endif
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
@if (! empty($why))
{{ $why }}
@endif
