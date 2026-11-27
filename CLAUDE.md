# HoanTienAff – Claude Code Instructions

This repository's engineering rules are maintained in one shared source of truth:

- Read and follow @AGENTS.md for all coding, debugging, testing and review tasks.
- For the required investigation-to-verification workflow, also follow @docs/AI_WORKFLOW.md.
- Treat repository code, migrations, tests and current configuration as the source of truth; do not assume remembered project details are still current.
- Do not bypass approval requirements for destructive database operations, production changes, deployments or high-risk financial/business-rule changes.
- Before finishing, inspect the diff and provide a concise evidence-based completion report.

If an instruction in another file conflicts with these rules, explain the conflict and prioritize security, data safety and financial integrity. Do not silently choose a risky interpretation.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, run `graphify query "<question>"` before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. Read raw files only for lines the graph or an earlier read already located. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. When the answer is under a Markdown heading, `graphify section "<heading>"` prints that section's text, so the .md need not be opened. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.

## Quy tắc dùng Graphify cho HoanTien AFF

Mục `## graphify` ở trên do lệnh `graphify claude install` sinh ra, giữ nguyên để có thể gỡ bằng `graphify claude uninstall`. Mục này cụ thể hoá cách áp dụng cho dự án. **Khi hai mục khác nhau, áp dụng mục này.** Mục này không thay thế `AGENTS.md`: các quy tắc an toàn tài chính và dữ liệu vẫn được ưu tiên cao nhất.

- Bản đồ: `graphify-out/graph.json` (đồ thị có hướng). Tổng quan cho người: `docs/ARCHITECTURE_MAP.md`. Lệnh: `graphify` (`C:\Users\Administrator\.local\bin\graphify.exe`).
- Lệnh hay dùng: `graphify explain "X"`, `graphify path "A" "B"`, `graphify affected "path/File.php::Class"` (ai phụ thuộc X), `graphify query "..." --budget 1500`. Tên trùng (code và docs, hoặc nhiều lớp `CashbackCalculator`) thì dùng dạng `đường/dẫn.php::Tên`.

### Trước khi chỉnh sửa code
0. **Đọc trang module trước** (`docs/modules/<module>.md`, mục lục ở `docs/modules/README.md`): file chính, luồng, bẫy đã gặp, test cần chạy. Việc gọn trong một module thì đọc trang đó là đủ để bắt đầu, không cần dò cả dự án hay tra Graphify. Thêm hoặc đổi file chính, hoặc gặp bẫy mới, thì cập nhật luôn trang đó (giữ khoảng một màn hình).
1. Với chức năng phức tạp hoặc liên quan nhiều file, phải tham khảo Graphify để xác định các thành phần liên quan.
2. Tra dependency và luồng xử lý (`affected`, `path`, `explain`) trước khi quyết định sửa file nào.
3. Xác định các module khác có thể bị ảnh hưởng (xem `docs/ARCHITECTURE_MAP.md` §2, §4, §5).
4. Đọc source thực tế để xác minh kết quả Graphify trước khi kết luận.
5. Không dựa hoàn toàn vào sơ đồ Graphify để quyết định sửa code.

### Trong quá trình chỉnh sửa
1. Trước khi đổi interface, chữ ký method hoặc dữ liệu dùng chung (`User`, `Setting`, `AffiliateOrderItem`, `WalletService`/`WalletTransaction`, `LinkRequest`, lõi chính sách thẻ…), chạy `graphify affected` **và** grep `ClassName::class`/tên method để tìm đủ nơi phụ thuộc.
2. Không tự ý sửa những module không thuộc phạm vi yêu cầu.
3. Khi phát hiện tác động liên module, phải đánh giá và báo cáo cho người dùng **trước** khi mở rộng phạm vi sửa.
4. Không sửa code chỉ để làm sơ đồ Graphify đẹp hơn.

### Sau khi chỉnh sửa
1. Chạy các test phù hợp (theo `AGENTS.md` §5).
2. Nếu thay đổi ảnh hưởng kiến trúc hoặc dependency (thêm/xoá/đổi tên class, method, quan hệ giữa module), chạy `graphify update .`. Lệnh này chỉ chạy AST, không tốn token, không gửi dữ liệu ra ngoài. Sửa tài liệu trong `docs/` thì cập nhật bằng `/graphify . --update`.
3. Không để bản đồ lỗi thời lâu ngày. Nếu `graph.json` cũ hơn các thay đổi đáng kể, cập nhật trước khi dùng nó để phân tích.
4. Báo cáo những thay đổi quan trọng về kiến trúc trong báo cáo hoàn thành.

### Nguyên tắc sử dụng hợp lý
- Không cần gọi Graphify cho thay đổi nhỏ, đơn giản, chỉ liên quan một file độc lập. Khi đó grep/đọc file trực tiếp là đủ, kể cả khi hook `hook-guard` nhắc.
- Chủ động dùng Graphify khi phân tích bug phức tạp, thay đổi nghiệp vụ, thay đổi database, hoặc sửa thành phần dùng chung.
- Nếu Graphify không có dữ liệu hoặc dữ liệu chưa cập nhật, phải nói rõ và kiểm tra source trực tiếp.
- Không tuyên bố đã tham khảo Graphify nếu thực tế chưa chạy truy vấn.

### Giới hạn đã biết của bản đồ (phải tự kiểm tra thêm)
- **Chỉ tin cạnh `EXTRACTED`.** Cạnh `calls` INFERRED thường do trùng tên method (ví dụ `->count()`, `->config()`) và có thể sai hoàn toàn.
- Không thấy: `app(X::class)` hoặc container binding cùng namespace mà không qua `use`; route khai báo bằng FQCN trực tiếp trong `routes/web.php`; tên quan hệ Eloquent và magic method; Blade/Alpine; cột và khoá ngoại trong migration; liên kết HTTP giữa `affiliate-worker`/`reel-bot` (Node) và Laravel; thư mục `tests/` (không quét).
- Graphify chỉ là bản đồ tra cứu. Không đổi các quy tắc an toàn: không chạy migration, không deploy, không sửa `.env`, không đổi lịch chạy, không đụng logic tài chính khi chưa được duyệt.
