<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\UserFacingException;
use App\Http\Controllers\Controller;
use App\Models\LineUser;
use App\Services\Line\AiUsageLimiter;
use App\Services\Line\LineMessagingClient;
use App\Services\Line\PushQuota;
use App\Services\Line\StaffReplySender;
use Illuminate\Http\Request;

/** 管理画面：LINE会話の一覧・履歴、有人対応の切り替え、スタッフ返信 */
class LineConversationController extends Controller
{
    public const FILTERS = [
        '' => 'すべて',
        'waiting' => '対応待ち',
        'human' => '有人対応中',
        'blocked' => 'ブロック',
    ];

    public function index(Request $request, AiUsageLimiter $limiter, PushQuota $quota, LineMessagingClient $line)
    {
        $filter = (string) $request->query('filter', '');

        $users = LineUser::query()
            ->with(['latestMessage', 'latestTalk'])
            ->when($filter === 'waiting', fn ($q) => $q->waitingForStaff())
            ->when($filter === 'human', fn ($q) => $q->where('ai_enabled', false)->where('status', 'active'))
            ->when($filter === 'blocked', fn ($q) => $q->where('status', 'blocked'))
            ->orderByDesc('last_message_at')
            ->paginate(30)
            ->withQueryString();

        return view('admin.line.index', [
            'users' => $users,
            'filter' => $filter,
            'filters' => self::FILTERS,
            'connected' => $line->isConfigured(),
            'aiEngine' => filled(config('line.ai.api_key')) ? config('line.ai.model') : 'モック応答（APIキー未設定）',
            'stats' => [
                '友だち' => LineUser::where('status', 'active')->count(),
                '対応待ち' => LineUser::query()->waitingForStaff()->count(),
                '本日のAI応答' => $limiter->totalToday() . ' / ' . config('line.ai.daily_limit_total'),
                '今月のPush' => $quota->usedThisMonth() . ' / ' . $quota->limit(),
            ],
        ]);
    }

    public function show(LineUser $lineUser, PushQuota $quota, AiUsageLimiter $limiter)
    {
        $messages = $lineUser->messages()->latest('id')->limit(200)->get()->reverse()->values();

        return view('admin.line.show', [
            'user' => $lineUser->load('customer'),
            'reservations' => $lineUser->reservations()->with(['service', 'notices'])
                ->orderByDesc('date')->orderByDesc('starts_at')->limit(10)->get(),
            'staffRemaining' => $quota->staffRemainingToday(),
            'messages' => $messages,
            'aiToday' => $limiter->userToday($lineUser),
            'aiLimit' => (int) config('line.ai.daily_limit_per_user'),
        ]);
    }

    public function updateMode(Request $request, LineUser $lineUser)
    {
        $validated = $request->validate(['ai_enabled' => ['required', 'boolean']]);

        if ($validated['ai_enabled']) {
            $lineUser->switchToAi();
            $message = 'AI応答に戻しました';
        } else {
            $lineUser->switchToHuman('スタッフが手動で切り替え');
            $message = '有人対応モードにしました（AIは返信しません）';
        }

        return back()->with('success', $message);
    }

    public function reply(Request $request, LineUser $lineUser, StaffReplySender $sender)
    {
        $validated = $request->validate(['text' => ['required', 'string', 'max:2000']], [], ['text' => '返信内容']);

        try {
            $log = $sender->send($lineUser, trim($validated['text']));
        } catch (UserFacingException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $how = $log->delivery === 'reply' ? '返信（Reply・無料）' : 'Push';

        return back()->with('success', $log->status === LineMessagingClient::DRY_RUN
            ? "{$how}として記録しました（LINE未接続のため実際には送っていません）"
            : "{$how}で送信しました");
    }
}
