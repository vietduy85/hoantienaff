<?php

/**
 * Tạo / xoá phiên đăng nhập TẠM để đo tốc độ trang cần đăng nhập (chỉ dùng cho measure-pages.ps1).
 *
 *   php scripts/perf/perf-session.php create <userId> <outJsonFile>
 *   php scripts/perf/perf-session.php delete <sessionId>
 *
 * - Ghi cookie đã mã hoá vào <outJsonFile> (KHÔNG in ra màn hình); script đo xoá file ngay sau khi đọc.
 * - Phiên chỉ tồn tại tới khi gọi "delete" (measure-pages.ps1 luôn gọi trong finally).
 * - Chỉ hỗ trợ SESSION_DRIVER=file (cấu hình hiện tại).
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$action = $argv[1] ?? '';

if (config('session.driver') !== 'file') {
    fwrite(STDERR, "Chi ho tro SESSION_DRIVER=file\n");
    exit(2);
}

if ($action === 'create') {
    $user = User::findOrFail((int) ($argv[2] ?? 0));
    $out = (string) ($argv[3] ?? '');
    if ($out === '') {
        fwrite(STDERR, "Thieu duong dan file ket qua\n");
        exit(2);
    }

    $session = app('session')->driver();
    $session->start();
    $session->put(auth()->guard('web')->getName(), $user->getAuthIdentifier());
    $session->save();

    $name = config('session.cookie');
    $encrypter = app('encrypter');
    $value = $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$session->getId(), false);

    file_put_contents($out, json_encode(['cookie' => $name, 'value' => $value, 'id' => $session->getId()]));
    echo "OK user={$user->id}\n";
    exit(0);
}

if ($action === 'delete') {
    $id = (string) ($argv[2] ?? '');
    if (! preg_match('/^[A-Za-z0-9]{40}$/', $id)) {
        fwrite(STDERR, "Session id khong hop le\n");
        exit(2);
    }
    $file = rtrim(config('session.files'), '/\\').DIRECTORY_SEPARATOR.$id;
    if (is_file($file)) {
        unlink($file);
    }
    echo is_file($file) ? "CON\n" : "DA XOA\n";
    exit(0);
}

fwrite(STDERR, "Dung: create <userId> <outJson> | delete <sessionId>\n");
exit(2);
