# AI Aura cho WordPress

Plugin cài vào site WordPress/WooCommerce của khách (service 11). Plugin chỉ là giao diện và gọi Public API của `../app` bằng API key. Prompt, skill và model không nằm trong repo này.

## Cài

Cần PHP 8.1+ và WordPress 6.4+. WooCommerce không bắt buộc: không có thì plugin vẫn bật, chỉ ẩn ô trên sản phẩm.

Đặt thư mục này thành `wp-content/plugins/aiaura` (tên thư mục `aiaura` để sau này cập nhật đúng bản). Trong admin, vào **Plugin** và bật **AI Aura**.

Trang **AI Aura** ở menu trái: dán URL gốc của máy chủ (không kèm `/api`) và API key. Key lưu trong option `aiaura_settings`, không tự nạp ở mọi request, không hiện lại trên form. Chỉ tài khoản `manage_options` xem và sửa trang này.

Máy local được dùng `http://localhost` hoặc `http://127.0.0.1` (kèm cổng, ví dụ `http://127.0.0.1:8000`). Máy khác phải là `https`.

Tắt plugin thì giữ cài đặt. Xoá plugin thì xoá luôn API key.

## Khung đã có

| Phần | Việc |
|---|---|
| `aiaura.php` | Header plugin, hằng số, nạp các file |
| `includes/class-settings.php` | Trang cài đặt |
| `includes/class-api-client.php` | `GET /api/v1/skills`, `POST /api/v1/skills/{slug}/runs`, `GET /api/v1/runs/{id}` |
| `includes/class-rest.php` | Route nội bộ `aiaura/v1`. Trình duyệt không nhận API key |
| `includes/class-product.php` | Ô trên trang sửa sản phẩm (khi có WooCommerce) |
| `includes/class-updates.php` | Hook cập nhật của WordPress, chờ service Release |
| `uninstall.php` | Xoá option khi gỡ plugin |

Tác vụ dài: màn hình sản phẩm (sau này) gọi `POST aiaura/v1/skills/{slug}/runs`, nhận mã lần chạy, rồi hỏi `GET aiaura/v1/runs/{id}` cho tới khi xong. Mỗi request tối đa 20 giây.

Cập nhật: filter `aiaura_release_url` sẽ là gốc của service Release. Chưa có service thì plugin không hỏi bản mới.

## Chưa có

Public API phía `app/` chưa mở, nên **Kiểm tra kết nối** sẽ báo không tới được máy chủ. Chưa có nút viết mô tả, chưa có webhook, chưa có màn danh sách skill.
