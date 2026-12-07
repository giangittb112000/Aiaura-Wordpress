# AI Aura — WordPress plugin

Service 11 trong `../docs.md`: plugin cài vào site WordPress/WooCommerce của khách, gọi Public API của `../app`.

## Stack đã chốt

PHP thuần, không bundle JS, không Composer. PHP 8.1+, WordPress 6.4+. WooCommerce là tuỳ chọn: không có thì plugin vẫn bật, chỉ không hiện Content AI. File chính là `aiaura.php`. Khi đóng gói, thư mục plugin phải tên `aiaura`. Workflow dùng Node.js 22 và esbuild `0.28.2` chỉ để minify JS/CSS trong bản ZIP, giữ tên file, không source map; không sửa source gốc hoặc yêu cầu Node trên hosting khách.

| File | Việc |
|---|---|
| `includes/class-settings.php` | Trang **AI Aura**, option `aiaura_settings`, `product_skill_slug` |
| `includes/class-api-client.php` | Public API: skills, runs, `Idempotency-Key` |
| `includes/class-run-repository.php` | Table `{prefix}aiaura_runs`, một run active / product |
| `includes/class-rest.php` | REST `aiaura/v1`, key không xuống trình duyệt |
| `includes/class-product.php` | Content AI: toolbar, modal, banner (classic product edit) |
| `assets/product-admin.js` / `.css` | Poll, preview 4 tab, apply editors + SEO |
| `includes/class-updates.php` | Hỏi `releases/latest` khi WordPress kiểm tra bản cập nhật |
| `uninstall.php` | Xoá option + drop `aiaura_runs` |

Tác vụ dài: `POST …/skills/{slug}/runs` rồi browser poll `GET …/runs/{id}` (không WP-Cron). Timeout mỗi lần gọi tối đa 20 giây (`aiaura_http_timeout`, trần 20).

Content AI MVP: **classic** product editor only (`#content`, `#excerpt`). Không block product editor phase 1.

Spec/wireframe: `wireframe.html`.

## Ranh giới bắt buộc

- Plugin **chỉ** là giao diện và gọi Public API bằng API key do khách dán vào. Không chứa prompt, skill, tên model hay logic AI nào. Repo này coi như public: bất kỳ ai cài plugin đều đọc được mã nguồn.
- Không gọi thẳng hãng AI hay dịch vụ bên ngoài. Mọi thứ đi qua Public API.
- API key lưu bằng Options API của WordPress, không autoload, không in ra HTML hay log, và chỉ người có quyền `manage_options` xem hoặc sửa được.
- Woo DB (`wp_posts` / meta) chỉ đổi sau user **Điền** + **Cập nhật** sản phẩm — plugin không `wp_update_post` sau apply.
- Cập nhật phiên bản qua GitHub Release. Header `Update URI` để WordPress gọi `update_plugins_github.com`. URL thật nằm ở `Updates::RELEASE_API`. Zip do `.github/workflows/release.yml` đóng khi có tag `vX.Y.Z` trùng `Version` trong `aiaura.php`. Đẩy lên `main` chỉ tạo artifact, không phải bản site khách thấy.

## Quy ước WordPress

- Tiền tố `aiaura_` cho mọi hàm, option, hook và handle script. Nonce và kiểm tra quyền (`current_user_can`) cho mọi action và AJAX/REST. Sanitize khi nhận dữ liệu, escape khi in ra.
- Chữ hiển thị viết tiếng Việt, bọc trong hàm i18n (`__()`, `esc_html__()`) với text domain `aiaura`.
- Khi Public API đổi, cập nhật plugin trong một commit riêng ở repo này. Hai repo được commit độc lập.
