<?php

namespace App\Http\Controllers;

use App\Models\LtoNotification;
use App\Services\ProcessingNotificationReminders;
use App\Services\ProcessingNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

class NotificationController extends Controller
{
    public function __construct(private readonly ProcessingNotifications $notifications) {}

    public function index(Request $request, ProcessingNotificationReminders $reminders): JsonResponse
    {
        $filter = $request->validate(['region' => ['nullable', 'string', 'max:48']]);
        // Defer reminder scans until after the response is flushed so polling never stalls navigation.
        app()->terminating(static function () use ($reminders): void {
            try {
                if (\Illuminate\Support\Facades\Cache::add('glps:notification-reminders-web', true, now()->addMinutes(5))) {
                    $reminders->run();
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        $user = $request->user();
        $inbox = $this->notifications->inbox($user);
        $regionLocked = $user->hasRegionalNotificationScope();
        if ($regionLocked) {
            $regions = array_filter([$user->assignedArea()]);
            $unreadCount = (clone $inbox)->whereNull('read_at')->count();
            $filtered = isset($filter['region'])
                ? (clone $inbox)->where('region', $filter['region'])
                : clone $inbox;
            $filteredUnreadCount = isset($filter['region'])
                ? ($filter['region'] === $user->assignedArea() ? $unreadCount : (clone $filtered)->whereNull('read_at')->count())
                : null;
        } else {
            $regionSummary = (clone $inbox)
                ->select('region')
                ->selectRaw('SUM(CASE WHEN read_at IS NULL THEN 1 ELSE 0 END) as unread_total')
                ->groupBy('region')
                ->orderBy('region')
                ->get();
            $regions = $regionSummary->pluck('region')
                ->filter(fn ($r) => $user->canAccessArea((string) $r))
                ->values();
            $unreadCount = (int) $regionSummary->sum('unread_total');
            $filtered = isset($filter['region'])
                ? (clone $inbox)->where('region', $filter['region'])
                : clone $inbox;
            $filteredUnreadCount = isset($filter['region'])
                ? (int) ($regionSummary->firstWhere('region', $filter['region'])?->unread_total ?? 0)
                : null;
        }
        $items = (clone $filtered)->orderByRaw('CASE WHEN read_at IS NULL THEN 0 ELSE 1 END')
            ->latest()->orderByDesc('id')->simplePaginate(20);

        return response()->json([
            'user_id' => $user->id,
            'unread_count' => $unreadCount,
            'filtered_unread_count' => $filteredUnreadCount,
            'regions' => $regions,
            'region_locked' => $regionLocked,
            'notifications' => $items->getCollection()->map(fn (LtoNotification $item) => [
                'id' => $item->id,
                'title' => $item->title,
                'message' => $item->message,
                'kind' => $item->kind,
                'region' => $item->region,
                'read' => $item->read_at !== null,
                'time' => $item->created_at->diffForHumans(),
                'url' => route('notifications.open', $item->id),
                'read_url' => route('notifications.read', $item->id),
            ]),
            'next_page' => $items->hasMorePages() ? $items->currentPage() + 1 : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $this->notification($request, $notification)->markAsRead();

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $region = $request->validate(['region' => ['nullable', 'string', 'max:48']])['region'] ?? null;
        $this->notifications->inbox($request->user())->whereNull('read_at')
            ->when($region, fn ($query) => $query->where('region', $region))
            ->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function open(Request $request, string $notification): RedirectResponse
    {
        $item = $this->notification($request, $notification);
        $item->markAsRead();

        return redirect()->to($item->destination())->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $notification): JsonResponse
    {
        $item = $this->notification($request, $notification);
        abort_if($item->read_at, 404);

        return response()->json([
            'title' => $item->title,
            'body' => $item->region.' · '.$item->message,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function notification(Request $request, string $id): LtoNotification
    {
        return $this->notifications->inbox($request->user())->findOrFail($id);
    }
}
