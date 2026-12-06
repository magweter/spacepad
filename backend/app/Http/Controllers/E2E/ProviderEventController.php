<?php

namespace App\Http\Controllers\E2E;

use App\E2E\E2EGuard;
use App\Http\Controllers\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProviderEventController extends Controller
{
    public function store(Request $request, string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate(['title' => 'required|string', 'start' => 'required|date', 'end' => 'required|date', 'allDay' => 'boolean']);

        $start = Carbon::parse($data['start']);
        $end = Carbon::parse($data['end']);
        $id = E2EGuard::gateway($display)->create($display, E2EGuard::title($data['title']), $start, $end, (bool) ($data['allDay'] ?? false));
        E2EGuard::rememberSlot($display, $start, $end);

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, string $display, string $eventId): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate(['title' => 'nullable|string', 'start' => 'nullable|date', 'end' => 'nullable|date']);
        $gateway = E2EGuard::gateway($display);

        abort_unless(E2EGuard::isOurs($gateway->get($display, $eventId)), 422, 'Not an E2E meeting.');
        if (isset($data['title'])) {
            E2EGuard::title($data['title']);
        }

        $start = isset($data['start']) ? Carbon::parse($data['start']) : null;
        $end = isset($data['end']) ? Carbon::parse($data['end']) : null;
        $gateway->update($display, $eventId, $data['title'] ?? null, $start, $end);
        if ($start && $end) {
            E2EGuard::rememberSlot($display, $start, $end);
        }

        return response()->json(['ok' => true]);
    }

    /** Deletes every organiser copy titled exactly ?title= (an E2E title) from yesterday to two days ahead. */
    public function destroyTitled(Request $request, string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $title = E2EGuard::title($request->query('title'));
        $gateway = E2EGuard::gateway($display);

        $deleted = 0;
        foreach ($gateway->listOwn($display, now()->subDay(), now()->addDays(2)) as $event) {
            if ($event['title'] === $title) {
                $gateway->delete($display, $event['id']);
                $deleted++;
            }
        }

        return response()->json(['deleted' => $deleted]);
    }

    public function destroy(string $display, string $eventId): JsonResponse
    {
        $display = E2EGuard::display($display);
        $gateway = E2EGuard::gateway($display);

        abort_unless(E2EGuard::isOurs($gateway->get($display, $eventId)), 422, 'Not an E2E meeting.');
        $gateway->delete($display, $eventId);

        return response()->json(['ok' => true]);
    }

    public function index(Request $request, string $display): JsonResponse
    {
        $display = E2EGuard::display($display);
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date']);

        return response()->json([
            'events' => E2EGuard::gateway($display)->list($display, Carbon::parse($data['from']), Carbon::parse($data['to'])),
        ]);
    }
}
