// Chạy bot và tự chạy lại khi admin bấm "Chạy lại bot" trên web (bot thoát với mã 75).
// Bot thoát vì lý do khác (Ctrl+C, mã bot sai, lỗi cấu hình) thì dừng hẳn, không lặp vô hạn.
import { spawn } from 'node:child_process';

const RESTART_EXIT_CODE = 75;
const args = process.argv.slice(2);
let stopping = false;

// Ctrl+C gửi tới cả bot; để bot tự dọn dẹp rồi thoát, supervisor chờ theo.
process.on('SIGINT', () => { stopping = true; });

function start() {
    const child = spawn(
        process.execPath,
        ['--use-system-ca', '--env-file=.env', 'bot.mjs', ...args],
        { stdio: 'inherit', env: { ...process.env, REEL_BOT_SUPERVISED: '1' } },
    );
    child.on('exit', (code) => {
        if (code === RESTART_EXIT_CODE && !stopping) {
            console.log(new Date().toLocaleString('vi-VN'), '- Chạy lại bot...');
            setTimeout(start, 2000);
            return;
        }
        process.exit(code ?? 0);
    });
}

start();
