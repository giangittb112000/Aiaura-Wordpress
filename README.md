# AI Aura cho WordPress

Plugin cài vào site WordPress/WooCommerce của khách (service 11). Plugin chỉ là giao diện và gọi Public API của `../app` bằng API key. Prompt, skill và model không nằm trong repo này.

## Cài

Cần PHP 8.1+ và WordPress 6.4+. WooCommerce không bắt buộc: không có thì plugin vẫn bật, chỉ ẩn Content AI trên sản phẩm.

Đặt thư mục này thành `wp-content/plugins/aiaura` (tên thư mục `aiaura` để sau này cập nhật đúng bản). Trong admin, vào **Plugin** và bật **AI Aura**.

Trang **AI Aura** ở menu trái hướng dẫn lấy key trên **https://aiaura.click/api-keys** (đăng ký `/register` nếu chưa có tài khoản). URL máy chủ mặc định là `https://aiaura.click`. Key có dạng `aura_` + 40 ký tự, lưu trong option `aiaura_settings`, không tự nạp ở mọi request, không hiện lại trên form — chỉ nhãn `aura_xxxx…` để nhận biết.

Khi có WooCommerce, cài đặt có thêm **Skill mô tả sản phẩm** (mặc định `mo-ta-san-pham-seo`). Skill phải **bật** trên AI Aura (worker + Redis chạy).

**Kiểm tra kết nối** gọi `GET /api/v1/skills` với key trong ô (hoặc key đã lưu). Dev có thể đổi host mặc định bằng filter `aiaura_default_api_base` (ví dụ `http://127.0.0.1:8000`).

Để trống ô URL sẽ dùng máy chủ mặc định khi kiểm tra và khi lưu. Plugin chỉ dùng lại key đã lưu khi giao thức, tên máy chủ và cổng trùng với cài đặt đã lưu. Khi đổi máy chủ, nhập key của máy chủ mới hoặc xoá key cũ để lưu cấu hình chưa kết nối. Dùng URL gốc cuối cùng của máy chủ vì các request API có key dừng khi gặp chuyển hướng.

Máy local được dùng `http://localhost` hoặc `http://127.0.0.1` (kèm cổng). Máy khác phải là `https`.

Tắt plugin thì giữ cài đặt và bảng run. Xoá plugin thì xoá API key và bảng `{prefix}aiaura_runs`.

## Content AI (WooCommerce)

Chỉ trên **Sửa sản phẩm** đã lưu (`post.php`, classic editor). Không hiện trên **Thêm sản phẩm**. Chưa hỗ trợ block product editor (Gutenberg).

Luồng:

1. Nút **Content AI** cạnh vùng mô tả dài → modal nhập (form theo skill) → `POST aiaura/v1/skills/{slug}/runs` (header `Idempotency-Key`, body có `product_id`).
2. Khi đang xem, trình duyệt poll `GET aiaura/v1/runs/{id}?product_id=` sau mỗi 3 giây tính từ response trước (không WP-Cron, không gửi chồng request). Tab ở nền dùng 15 giây; quay lại tab kiểm tra ngay. Chỉ lỗi tạm thời mới tăng thời gian chờ: 6/12/24/30 giây, dừng sau 5 lỗi liên tiếp và hiện **Thử lại**. Lỗi quyền/key/run dừng ngay; đóng modal cũng dừng poll. Giao diện chờ có ngôi sao AI xoay, thanh hoạt động và số bước; không dùng phần trăm để ước lượng thời gian còn lại. Tắt chuyển động nếu thiết bị chọn `prefers-reduced-motion`.
3. Xem trước 4 tab → **Điền đã chọn** gọi `POST aiaura/v1/product/sanitize-html` rồi điền `#content`, `#excerpt`, Yoast/Rank Math nếu có.
4. User bấm **Cập nhật** sản phẩm trên Woo để lưu DB. Plugin không gọi `wp_update_post` tự động.

Editor Classic Visual của WordPress dùng TinyMCE có sẵn. Nếu tắt Visual hoặc không có TinyMCE, plugin điền HTML vào textarea `#content` và `#excerpt` của chế độ Text. Không cần cài TinyMCE riêng. Không có Yoast/Rank Math thì hai checkbox điền SEO bị vô hiệu hóa, vẫn xem/copy nội dung SEO và lưu hai mô tả bình thường. Chưa tích hợp block product editor hoặc page builder thay thế các editor này.

Bảng `{prefix}aiaura_runs`: **một row / `product_id`**, thay thế bằng upsert atomic. Tab cũ không được cập nhật trạng thái hoặc xoá con trỏ của run mới. **Bỏ run** hoặc sau **Điền** → `DELETE aiaura/v1/products/{id}/content-run` kèm `run_id` (không hủy job trên AI Aura).

Request tạo run bị lỗi vẫn giữ `Idempotency-Key` trong tab (session storage nếu có), kể cả khi đóng/mở lại modal hoặc tải lại trang. Cùng dữ liệu dùng lại key; thay dữ liệu hoặc chủ động tạo yêu cầu mới sẽ sinh key mới. Nếu database WordPress chưa lưu được con trỏ, REST trả `503` để thử lại cùng yêu cầu. Preview chỉ nhận các thẻ trong allowlist, không nhận thuộc tính HTML; khi **Điền** vẫn lọc lại bằng `wp_kses` phía server. Form đọc `kind` và chỉ hiện/gửi yêu cầu thêm khi skill bật `allow_extra`.

Wireframe/spec UI: `wireframe.html` (tab Checklist dev).

| File | Việc |
|---|---|
| `includes/class-run-repository.php` | Bảng `aiaura_runs`, CRUD |
| `includes/class-product.php` | Toolbar, banner, modal, HTML allowlist |
| `assets/product-admin.js` / `.css` | Modal, poll, preview, apply |
| `includes/class-rest.php` | Proxy + guard `product_id`, khóa slug skill |

REST nội bộ (key không xuống browser): `connection`, `products/{id}/content-run`, `skills/{slug}`, `skills/{slug}/runs`, `runs/{id}`, `product/sanitize-html`.

Mỗi request HTTP tới AI Aura tối đa 20 giây (`aiaura_http_timeout`, trần 20).

## Cập nhật phiên bản

Header `Update URI` trỏ tới repo GitHub. WordPress thấy host `github.com` thì gọi code trong `includes/class-updates.php`, hỏi:

```
https://api.github.com/repos/giangittb112000/Aiaura-Wordpress/releases/latest
```

File zip nằm ở `browser_download_url` của asset `aiaura.zip`, đúng repo và tag phát hành. Không nhận bản draft/prerelease.

Trang **AI Aura → Cập nhật plugin** hiển thị phiên bản đang dùng. Bấm **Kiểm tra cập nhật** để bỏ cache và hỏi GitHub ngay; có bản mới sẽ hiện **Cập nhật ngay**, dùng màn hình cài đặt chuẩn của WordPress. Kiểm tra không tự cài và không cần API key. Nếu GitHub lỗi, giao diện báo lỗi để thử lại.

Tự động cập nhật AI Aura được bật một lần khi quản trị viên có quyền cập nhật plugin mở trang quản trị sau khi cài/nâng cấp. Sau đó có thể bật/tắt ngay trong trang AI Aura hoặc danh sách Plugin; lựa chọn tắt được giữ nguyên. Chỉ cấu hình AI Aura, giữ nguyên lựa chọn của plugin khác. WordPress kiểm tra và cài theo lịch của website (WP-Cron và quyền ghi file/thiết lập hosting); không có push hoặc cam kết cập nhật ngay khi phát hành. Quyền `update_plugins` và nonce WordPress bảo vệ các thao tác kiểm tra, bật/tắt và cài đặt.

Khi phát hành: tăng `Version` trong `aiaura.php` và `AIAURA_VERSION`, merge `main`, tag `vX.Y.Z` trùng số version, push tag. Trong zip, thư mục gốc là `aiaura`.

Workflow dùng Node.js 22 và esbuild `0.28.2` để minify các file JS/CSS trong `assets/` vào bản đóng gói. Giữ nguyên tên file để WordPress nạp như trước; source trong repo vẫn dễ đọc, PHP giữ nguyên, không tạo source map. Node/esbuild chỉ cần lúc build, hosting khách không cần cài thêm. ZIP loại thư mục kiểm thử, dependency và kết quả build cũ. Minify giúp giảm dung lượng, không phải mã hóa chống sao chép.

## Kiểm thử hồi quy

- UI: chạy HTTP server ở thư mục plugin, mở `tests/product-admin.html`. Harness chạy mã JS thật trong iframe, giả lập REST và thời gian polling; kết quả ở trang và `window.testResults`. Bao phủ XSS, schema input, idempotency, giới hạn retry, run lỗi, tải lại kết quả và apply. Không gọi AI.
- Tích hợp: **chỉ dùng database WordPress/WooCommerce riêng cho test**, bật hai plugin và tạo admin `review`, rồi chạy `wp eval-file wp-content/plugins/aiaura/tests/wordpress.php`. Test dùng `wpdb`, REST, `wp_kses` và sản phẩm WooCommerce thật; HTTP tới AI Aura được mock. Bao phủ ghi đồng thời qua hai kết nối DB, lỗi ghi, phục hồi idempotency, quyền và con trỏ run cũ. Không chạy file này trên database khách hàng.
- Lưu cấu hình/cache: trên WordPress test có admin `review`, chạy `wp eval-file wp-content/plugins/aiaura/tests/settings-wordpress.php`. Kiểm tra lưu key lần đầu, đọc lại ngay sau khi tắt autoload, giữ/xoá/lưu lại key và không ảnh hưởng các cache khác. Dùng key giả, không gọi API. Khi ghi cấu hình, plugin chỉ xoá cache của option AI Aura để tránh đọc lại key rỗng trên persistent object cache.
- Cập nhật: trên WordPress test có admin `review`, chạy `wp eval-file wp-content/plugins/aiaura/tests/updates-wordpress.php`. Dùng metadata GitHub giả để kiểm tra nhận diện bản mới, bỏ cache khi bấm kiểm tra, quyền, giao diện, nguồn ZIP và giữ lựa chọn auto-update. Không tải/cài bản plugin mới.
- File `tests/` được loại khỏi zip phát hành. Harness chưa thay thế kiểm thử TinyMCE, Yoast/Rank Math và nonce đăng nhập trên staging.

## Kiểm thử thủ công (staging)

| # | Case |
|---|------|
| 1 | `post-new.php?post_type=product` — không nút Content AI |
| 2 | Sửa SP chưa cấu hình API — nút disabled / link settings |
| 3 | Start → poll → preview → điền dài+ngắn → Cập nhật Woo |
| 4 | Đóng tab khi `running` → mở Sửa → banner → tiếp tục |
| 5 | Run mới khi còn row → confirm ghi đè |
| 6 | **Bỏ run** → row xóa, banner mất |
| 7 | Apply → row xóa |
| 8 | User không `edit_products` — REST 403 |
| 9 | Skill tắt/sai — message API tiếng Việt |
| 10 | Retry cùng Idempotency-Key — một `run_id` |
