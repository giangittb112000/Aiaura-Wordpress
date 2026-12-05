# AI Aura — WordPress plugin

Service 11 trong `../docs.md`: plugin cài vào site WordPress/WooCommerce của khách, gọi Public API của `../app`. Repo này **chưa có code**. Stack (PHP thuần, build tool, cách đóng gói) chưa chốt: hỏi người dùng trước khi dựng khung.

## Ranh giới bắt buộc

- Plugin **chỉ** là giao diện và gọi Public API bằng API key do khách dán vào. Không chứa prompt, skill, tên model hay logic AI nào. Repo này coi như public: bất kỳ ai cài plugin đều đọc được mã nguồn.
- Không gọi thẳng hãng AI hay dịch vụ bên ngoài. Mọi thứ đi qua Public API.
- API key lưu bằng Options API của WordPress, không in ra HTML hay log, và chỉ người có quyền `manage_options` xem hoặc sửa được.
- Tác vụ dài (bài SEO) nhận mã job và hỏi trạng thái, hoặc nhận webhook. Không giữ request chờ quá lâu.
- Cập nhật phiên bản qua service Release (10) của `app/`, theo cơ chế cập nhật chuẩn của WordPress.

## Quy ước WordPress

- Tiền tố `aiaura_` cho mọi hàm, option, hook và handle script. Nonce và kiểm tra quyền (`current_user_can`) cho mọi action và AJAX/REST. Sanitize khi nhận dữ liệu, escape khi in ra.
- Chữ hiển thị viết tiếng Việt, bọc trong hàm i18n (`__()`, `esc_html__()`) với text domain `aiaura`.
- Khi Public API đổi, cập nhật plugin trong một commit riêng ở repo này. Hai repo được commit độc lập.
