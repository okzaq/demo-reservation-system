<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 画面にそのまま出してよい文面を持つ例外。
 *
 * RuntimeException を捕まえて表示すると、データベースのエラー（QueryException も RuntimeException の仲間）まで
 * 拾ってしまい、SQL や個人情報が画面に出る。画面に出すエラーは必ずこの例外で投げ、これだけを捕まえる。
 */
class UserFacingException extends RuntimeException
{
}
