<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailLog;

class MailLogController extends Controller
{
    public function index()
    {
        return view('admin.mail_logs.index', [
            'logs' => MailLog::with('reservation')->orderByDesc('id')->paginate(20),
        ]);
    }
}
