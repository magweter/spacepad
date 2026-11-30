{{--
    The Spacepad email, after the email designs in the portal prototype: a white card on a light
    ground, the logo with the workspace, an optional label, the headline, the text, label and value
    rows, the buttons, and a footer that says why the email came. Email clients ignore stylesheets
    and CSS variables, so the design tokens are written out here with their token names.
--}}
@php
    $c = [
        'ground' => '#F5F7FA',     // --surface-panel
        'card' => '#FFFFFF',       // --surface
        'line' => '#E2E8F0',       // --line
        'lineSoft' => '#F1F5F9',   // --line-soft
        'raised' => '#F8FAFC',     // --surface-raised
        'ink' => '#0F172A',        // --text
        'ink2' => '#334155',       // --text-2
        'muted' => '#64748B',      // --text-muted
        'navy' => '#14213D',       // --brand-navy
    ];
    $tones = [
        'neutral' => ['#F1F5F9', '#475569', '#94A3B8'],
        'attention' => ['#FEF3C7', '#92400E', '#D97706'], // --status-checkin-*
        'success' => ['#DCFCE7', '#166534', '#16A34A'],   // --status-available-*
        'danger' => ['#FEE2E2', '#991B1B', '#DC2626'],    // --status-reserved-*
    ];
    $font = "Inter, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    $heading = $title ?? $greeting ?? null;
    $selfHosted = (bool) config('settings.is_self_hosted');
    $host = parse_url(config('app.url'), PHP_URL_HOST);
    $tone = $tones[$label['tone'] ?? 'neutral'] ?? $tones['neutral'];
    $paragraph = "margin:0 0 16px;font-size:15px;line-height:1.6;color:{$c['ink2']};";
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>{{ $subject ?? config('app.name') }}</title>
</head>
<body style="margin:0;padding:0;background:{{ $c['ground'] }};">
@if (! empty($preheader))
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:{{ $c['ground'] }};font-family:{{ $font }};">
<tr><td align="center" style="padding:32px 16px 40px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">

    {{-- The card --}}
    <tr><td style="background:{{ $c['card'] }};border:1px solid {{ $c['line'] }};border-radius:14px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
            <tr><td style="padding:20px 32px;border-bottom:1px solid {{ $c['lineSoft'] }};">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>
                    <td style="font-size:15px;font-weight:700;color:{{ $c['navy'] }};">
                        <img src="{{ asset('images/email-logo.png') }}" width="32" height="32" alt="" style="display:inline-block;vertical-align:middle;border-radius:9px;border:0;overflow:hidden;">
                        <span style="vertical-align:middle;padding-left:8px;">Spacepad</span>
                    </td>
                    @if (! empty($workspace))
                        <td align="right" style="font-size:13px;line-height:1.3;color:{{ $c['ink'] }};font-weight:600;">
                            <span style="display:block;font-size:11px;font-weight:500;color:{{ $c['muted'] }};">Workspace</span>{{ $workspace }}
                        </td>
                    @endif
                </tr></table>
            </td></tr>

            <tr><td style="padding:28px 32px 32px;">
                @if (! empty($label))
                    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px;"><tr>
                        <td style="background:{{ $tone[0] }};color:{{ $tone[1] }};border-radius:999px;padding:4px 10px;font-size:12px;font-weight:600;">
                            <span style="display:inline-block;width:7px;height:7px;border-radius:999px;background:{{ $tone[2] }};vertical-align:middle;margin-right:4px;"></span><span style="vertical-align:middle;">{{ $label['text'] }}</span>
                        </td>
                    </tr></table>
                @endif

                @if ($heading)
                    <h1 style="margin:0 0 16px;font-size:30px;line-height:1.2;font-weight:700;letter-spacing:-0.025em;color:{{ $c['ink'] }};">{{ $heading }}</h1>
                @endif

                @foreach ($introLines as $line)
                    <p style="{{ $paragraph }}">{{ $line }}</p>
                @endforeach

                @if (! empty($details))
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:4px 0 20px;background:{{ $c['raised'] }};border:1px solid {{ $c['line'] }};border-radius:12px;">
                        @foreach ($details as $label => $value)
                            <tr>
                                <td valign="top" style="padding:10px 16px;font-size:14px;color:{{ $c['muted'] }};white-space:nowrap;{{ $loop->last ? '' : "border-bottom:1px solid {$c['line']};" }}">{{ $label }}</td>
                                <td valign="top" align="right" style="padding:10px 16px;font-size:14px;font-weight:500;color:{{ $c['ink'] }};{{ $loop->last ? '' : "border-bottom:1px solid {$c['line']};" }}">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endif

                @if (! empty($actionText) || ! empty($secondaryAction))
                    <table role="presentation" cellpadding="0" cellspacing="0" style="margin:4px 0 20px;"><tr>
                        @if (! empty($actionText))
                            <td style="padding:0 10px 0 0;">
                                <a href="{{ $actionUrl }}" style="display:inline-block;background:{{ $c['navy'] }};color:#FFFFFF;border:1px solid {{ $c['navy'] }};border-radius:10px;padding:13px 20px;font-size:14px;font-weight:600;text-decoration:none;">{{ $actionText }}</a>
                            </td>
                        @endif
                        @if (! empty($secondaryAction))
                            <td>
                                <a href="{{ $secondaryAction['url'] }}" style="display:inline-block;background:{{ $c['card'] }};color:{{ $c['navy'] }};border:1px solid {{ $c['line'] }};border-radius:10px;padding:13px 20px;font-size:14px;font-weight:600;text-decoration:none;">{{ $secondaryAction['text'] }}</a>
                            </td>
                        @endif
                    </tr></table>
                @endif

                @foreach ($outroLines as $line)
                    <p style="{{ $paragraph }}{{ $loop->last ? 'margin-bottom:0;' : '' }}">{{ $line }}</p>
                @endforeach

                @if (! empty($actionText))
                    <p style="margin:20px 0 0;font-size:12px;line-height:1.6;color:{{ $c['muted'] }};">Button not working? Open this link:<br><a href="{{ $actionUrl }}" style="color:{{ $c['muted'] }};word-break:break-all;">{{ $displayableActionUrl }}</a></p>
                @endif
            </td></tr>
        </table>
    </td></tr>

    {{-- Why this email came, and who sent it --}}
    <tr><td align="center" style="padding:16px 12px 0;font-size:12px;line-height:1.6;color:{{ $c['muted'] }};text-align:center;">
        @if (! empty($why))
            <p style="margin:0 0 6px;">{{ $why }}</p>
        @endif
        <p style="margin:0 0 6px;">
            <a href="{{ config('app.url') }}" style="color:{{ $c['muted'] }};text-decoration:underline;">Open Spacepad</a>
            @unless ($selfHosted)
                &nbsp;&middot;&nbsp;<a href="https://spacepad.io/contact" style="color:{{ $c['muted'] }};text-decoration:underline;">Help</a>
            @endunless
        </p>
        <p style="margin:0;">
            @if ($selfHosted)
                Sent by the Spacepad instance at {{ $host }}. Spacepad is open source software.
            @else
                Spacepad, made in the Netherlands. Hosted in the EU.
            @endif
        </p>
    </td></tr>

</table>
</td></tr>
</table>
</body>
</html>
