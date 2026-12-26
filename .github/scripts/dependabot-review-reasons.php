<?php

/**
 * Dependabot のPRに人の確認が必要な理由を1行で出力する（空なら自動でマージしてよい）。
 *
 * PRの説明文ではなく composer.lock の実際の差分で判定する。親パッケージの更新につられて
 * 間接依存がメジャーをまたいで上がることがあり、それはPRの更新一覧に載らないことがあるため。
 *
 * 使い方: php .github/scripts/dependabot-review-reasons.php <更新前のコミット> <更新後のコミット>
 */

// 自動ではマージしないパッケージ。
// anthropic-ai/sdk: テストは Http::fake なので、実APIとのやりとりが壊れてもテストでは気づけない
const MANUAL_PACKAGES = ['anthropic-ai/sdk'];

function git(string ...$args): string
{
    exec('git '.implode(' ', array_map('escapeshellarg', $args)), $output, $status);
    if ($status !== 0) {
        fwrite(STDERR, 'git '.implode(' ', $args)." に失敗\n");
        exit(1);
    }

    return implode("\n", $output);
}

/** @return array<string, string> パッケージ名 => バージョン */
function lockedVersions(string $commit): array
{
    $lock = json_decode(git('show', "$commit:composer.lock"), true, flags: JSON_THROW_ON_ERROR);

    return array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
}

function majorVersion(string $version): ?string
{
    return preg_match('/^v?(\d+)\./', $version, $m) ? $m[1] : null;
}

[, $before, $after] = $argv;
$reasons = [];

$otherFiles = array_diff(explode("\n", git('diff', '--name-only', $before, $after)), ['composer.json', 'composer.lock']);
if ($otherFiles) {
    $reasons[] = 'composer 以外のファイルが変わる（'.implode('、', $otherFiles).'）';
}

$old = lockedVersions($before);
foreach (lockedVersions($after) as $name => $version) {
    $oldVersion = $old[$name] ?? null;
    if ($oldVersion === null || $oldVersion === $version) {
        continue;
    }

    $change = "$name $oldVersion → $version";
    if (in_array($name, MANUAL_PACKAGES, true)) {
        $reasons[] = "手で確かめるパッケージ（{$change}）";
    } elseif (majorVersion($version) === null || majorVersion($version) !== majorVersion($oldVersion)) {
        $reasons[] = "メジャー更新（{$change}）";
    }
}

echo implode('、', $reasons);
