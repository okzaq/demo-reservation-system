<?php

namespace Tests\Feature;

use App\Models\LineMessage;
use App\Models\LineUser;
use App\Models\User;
use Database\Seeders\LineDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LineDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_見本の会話は何度流しても増えず_実在の友だちには触らない(): void
    {
        $real = LineUser::create(['line_user_id' => 'U1234567890', 'display_name' => '本物']);
        $real->messages()->create(['direction' => 'in', 'sender' => 'user', 'text' => '残る']);

        $this->seed(LineDemoSeeder::class);
        $messages = LineMessage::count();
        $this->seed(LineDemoSeeder::class);

        $this->assertSame(4, LineUser::count());
        $this->assertSame($messages, LineMessage::count());
        $this->assertSame(1, $real->messages()->count());
        $this->assertSame(1, LineUser::query()->waitingForStaff()->count());
    }

    public function test_管理画面に見本の会話が出る(): void
    {
        $this->seed(LineDemoSeeder::class);
        $this->actingAs(User::factory()->create());

        $this->get('/admin/line')->assertOk()->assertSee('見本 そうた')->assertSee('対応待ち');
        $user = LineUser::where('line_user_id', 'demo-sample-2')->firstOrFail();
        $this->get("/admin/line/{$user->id}")->assertOk()->assertSee('低刺激の薬剤もございます');
    }
}
