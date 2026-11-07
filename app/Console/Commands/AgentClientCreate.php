<?php

namespace App\Console\Commands;

use App\Models\Agent\AgentClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class AgentClientCreate extends Command
{
    protected $signature = 'agent:client-create {name : Tên Agent, vd "Zalo Bot"} {--scopes=link,links,cashback,credit_card : Danh sách scope (link, links, cashback, credit_card), cách nhau dấu phẩy}';

    protected $description = 'Tạo credential cho Agent API. Secret chỉ hiển thị MỘT lần.';

    public function handle(): int
    {
        $scopes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('scopes')))));
        $keyId = 'agt_'.Str::lower(Str::random(16));
        $secret = Str::random(48);

        AgentClient::create([
            'name' => $this->argument('name'),
            'key_id' => $keyId,
            'secret_hash' => hash('sha256', $secret),
            'scopes' => $scopes,
        ]);

        $this->info('Đã tạo Agent. Lưu secret ngay, sẽ không xem lại được:');
        $this->line("X-Agent-Key: {$keyId}");
        $this->line("Secret:      {$secret}");
        $this->line('Khóa ký HMAC = sha256(secret) dạng hex.');

        return self::SUCCESS;
    }
}
