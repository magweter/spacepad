{{-- Umami, cookieless. Only rendered where App\Services\FunnelTracking::shouldRenderUmami() says so. --}}
<script defer src="{{ config('services.umami.script_url') }}" data-website-id="{{ config('services.umami.website_id') }}"></script>
@if ($events = \App\Services\FunnelTracking::umamiEvents())
    <script>
        window.addEventListener('load', function () {
            @json($events).forEach(function (event) {
                if (window.umami) window.umami.track(event);
            });
        });
    </script>
@endif
