<?php

namespace App\Services\Line;

use App\Exceptions\UserFacingException;
use App\Models\LineUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LIFF から届いた IDトークンで本人を確かめる。
 * 画面から送られた userId はそのまま信用せず、必ず IDトークンを LINE に検証してもらう（なりすまし防止）。
 */
class LiffLogin
{
    public function __construct(private LineMessagingClient $line)
    {
    }

    /** @throws UserFacingException 本人確認できないとき */
    public function login(string $idToken): LineUser
    {
        $claims = $this->verify($idToken);
        $userId = $claims['sub'];

        // 友だち追加の Webhook と同時に来ることがあるので、LINE に問い合わせる前に行を作っておく
        $user = LineUser::firstOrCreate(['line_user_id' => $userId]);

        // 予約画面は友だちでなくても開ける。友だちでない人には Push が届かないため、状態を覚えておく
        $askedAt = now()->startOfSecond();
        $friend = $this->line->isFriend($userId);
        $user->refresh();
        if ($friend === false && $user->followed_at >= $askedAt) {
            $friend = true; // 問い合わせている間に友だち追加された
        }
        if ($friend === false) {
            $user->status = $user->isBlocked() ? 'blocked' : 'not_friend';
        } elseif ($friend === true && ! $user->canReceive()) {
            $user->fill(['status' => 'active', 'unfollowed_at' => null]);
        }
        // IDトークンに名前が入るのは、プロフィールの利用に同意した人だけ。友だちなら Messaging API からも取れる
        $name = $claims['name'] ?? null;
        $picture = $claims['picture'] ?? null;
        if (blank($name) && $friend && $user->display_name === '') {
            $profile = $this->line->profile($userId);
            [$name, $picture] = [$profile['displayName'] ?? null, $profile['pictureUrl'] ?? null];
        }
        if (filled($name)) {
            $user->display_name = mb_substr($name, 0, 255);
        }
        if (filled($picture)) {
            $user->picture_url = mb_substr($picture, 0, 512);
        }
        $user->save();

        return $user;
    }

    /** @return array{sub: string, name?: string, picture?: string} */
    private function verify(string $idToken): array
    {
        try {
            $response = Http::baseUrl(config('line.api_base'))->asForm()->acceptJson()->timeout(10)
                ->post('/oauth2/v2.1/verify', ['id_token' => $idToken, 'client_id' => Liff::channelId()]);
        } catch (ConnectionException) {
            throw new UserFacingException('LINEに接続できませんでした。少し時間をおいて、もう一度お試しください');
        }

        if ($response->successful() && filled($response->json('sub'))) {
            return $response->json();
        }

        // IDトークンそのものは記録しない
        Log::warning('[LINE LIFF] IDトークンを確認できませんでした', [
            'status' => $response->status(),
            'error' => $response->json('error_description'),
        ]);

        throw new UserFacingException('LINEでの本人確認ができませんでした。画面を閉じて、もう一度開いてください');
    }
}
