# AI Aura cho WordPress

Plugin cài vào site WordPress/WooCommerce của khách (service 11). Plugin chỉ là giao diện và gọi Public API của `../app` bằng API key. Prompt, skill và model không nằm trong repo này.

## Cài

Cần PHP 8.1+ và WordPress 6.4+. WooCommerce không bắt buộc: không có thì plugin vẫn bật, chỉ ẩn ô trên sản phẩm.

Đặt thư mục này thành `wp-content/plugins/aiaura` (tên thư mục `aiaura` để sau này cập nhật đúng bản). Trong admin, vào **Plugin** và bật **AI Aura**.

Trang **AI Aura** ở menu trái hướng dẫn lấy key trên **https://aiaura.click/api-keys** (đăng ký `/register` nếu chưa có tài khoản). URL máy chủ mặc định là `https://aiaura.click`. Key có dạng `aura_` + 40 ký tự, lưu trong option `aiaura_settings`, không tự nạp ở mọi request, không hiện lại trên form — chỉ nhãn `aura_xxxx…` để nhận biết.

**Kiểm tra kết nối** gọi `GET /api/v1/skills` với key trong ô (hoặc key đã lưu). Dev có thể đổi host mặc định bằng filter `aiaura_default_api_base` (ví dụ `http://127.0.0.1:8000`).

Để trống ô URL sẽ dùng máy chủ mặc định khi kiểm tra và khi lưu. Plugin chỉ dùng lại key đã lưu khi giao thức, tên máy chủ và cổng trùng với cài đặt đã lưu. Khi đổi máy chủ, nhập key của máy chủ mới hoặc xoá key cũ để lưu cấu hình chưa kết nối. Dùng URL gốc cuối cùng của máy chủ vì các request API có key dừng khi gặp chuyển hướng.

Máy local được dùng `http://localhost` hoặc `http://127.0.0.1` (kèm cổng). Máy khác phải là `https`.

Tắt plugin thì giữ cài đặt. Xoá plugin thì xoá luôn API key.

## Khung đã có

| Phần | Việc |
|---|---|
| `aiaura.php` | Header plugin, hằng số, nạp các file |
| `includes/class-settings.php` | Trang cài đặt |
| `includes/class-api-client.php` | `GET /api/v1/skills`, `POST /api/v1/skills/{slug}/runs`, `GET /api/v1/runs/{id}` |
| `includes/class-rest.php` | Route nội bộ `aiaura/v1`. Trình duyệt không nhận API key |
| `includes/class-product.php` | Ô trên trang sửa sản phẩm (khi có WooCommerce) |
| `includes/class-updates.php` | Hỏi GitHub Release khi WordPress kiểm tra bản cập nhật |
| `uninstall.php` | Xoá option khi gỡ plugin |

Tác vụ dài: màn hình sản phẩm (sau này) gọi `POST aiaura/v1/skills/{slug}/runs`, nhận mã lần chạy, rồi hỏi `GET aiaura/v1/runs/{id}` cho tới khi xong. Mỗi request tối đa 20 giây.

Cập nhật: header `Update URI` trỏ tới repo GitHub. WordPress thấy host `github.com` thì gọi code trong `includes/class-updates.php`. Code đó mới hỏi:

```
https://api.github.com/repos/giangittb112000/Aiaura-Wordpress/releases/latest
```

File zip nằm ở `browser_download_url` của asset `aiaura.zip`.

## Phát hành

Mỗi lần đẩy lên `main`, GitHub Action đóng `aiaura.zip` và để trong artifact của lần chạy. WordPress không đọc artifact.

Khi phát hành cho site khách: tăng `Version` trong `aiaura.php` và hằng số `AIAURA_VERSION` cho trùng nhau, merge vào `main`, rồi gắn tag đúng số đó.

```
git tag v0.2.0
git push origin v0.2.0
```

Tag lệch với `Version` thì Action dừng. Tag đúng thì Action tạo GitHub Release và đính `aiaura.zip`. Trong zip, thư mục gốc là `aiaura`.

## Chưa có

Public API phía `app/` chưa mở, nên **Kiểm tra kết nối** sẽ báo không tới được máy chủ. Chưa có nút viết mô tả, chưa có webhook, chưa có màn danh sách skill.
