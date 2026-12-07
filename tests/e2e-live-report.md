# Kiểm thử đầy đủ Content AI với Public API thật

Ngày: 07/12/2026. Kết quả: **PASS** cho luồng tạo nội dung → xem trước → điền editor/SEO → lưu sản phẩm nháp.

## Môi trường và dữ liệu

- WordPress riêng tại `http://127.0.0.1:8784`, database MariaDB riêng; dùng code plugin trong workspace.
- WordPress 7.1.5, WooCommerce 11.3.1, Yoast SEO 29.0, PHP 8.3.37.
- Bộ nhớ WordPress test: 256 MB. Khi thêm WooCommerce và Yoast, WP-CLI ở mức 128 MB không đủ bộ nhớ; đã tăng cấu hình của môi trường test.
- API thật: `https://aiaura.click`. Dùng key người dùng cung cấp, lưu bằng Options API, autoload `off`. Không ghi key vào file kiểm thử hoặc báo cáo.
- Skill `mo-ta-san-pham-seo`, 5 bước, run thật [#12](https://aiaura.click/admin/skill-runs/12).
- Sản phẩm WordPress test ID `13`, trạng thái `draft`; tên sản phẩm gửi cho AI: Đồng hồ thông minh Huawei Watch GT7.
- Nguồn: https://cellphones.com.vn/dong-ho-thong-minh-huawei-watch-gt7.html
- Chọn 1.000 từ; nhập nhóm khách hàng, giọng văn và yêu cầu thêm về WordPress/H2/H3, không hình ảnh, không tự thêm dữ kiện.
- Skill ban đầu tắt cho khách. Đã bật tạm khi tạo run, sau kiểm thử trả lại **tắt** và xác nhận các trường cấu hình khác không đổi.

## Kết quả thực thi

- Run `succeeded`, attempt `1`, thời gian xử lý **197.084 ms** (khoảng 3 phút 17 giây).
- Đã chạy đủ: nghiên cứu nguồn → outline → bản nháp → QC → biên tập cuối.
- Công cụ `fetch_page` và `seo_check` đều thành công.
- 7 lượt gọi model theo cấu hình skill phía server; plugin không chứa cấu hình model.
- Chi phí ghi nhận **$0.012726**; giá cho khách **0 credit**.
- Kết quả công khai chỉ có `final`, trạng thái nội dung `ready`; không lộ research, outline, draft, QC, prompt, model hoặc chi phí nội bộ.
- Mô tả dài **1.065 từ** theo khoảng trắng trên nội dung hiển thị, **5 H2 và 10 H3**, không ảnh.
- Có mô tả ngắn, SEO title 50 ký tự, meta description 126 ký tự, nguồn và cảnh báo về các dữ kiện shop chưa xác nhận.

## Các bước đã xác minh

| Kiểm tra | Kết quả quan sát |
|---|---|
| Lưu key, kiểm tra kết nối | Kết nối Public API thành công; ô key trống sau khi lưu, key không có trong HTML trang sửa sản phẩm. Khi skill đang tắt, API liệt kê 0 skill và xem metadata trả 404 đúng chính sách. |
| Form theo metadata | Có select 500/800/1000/1500/2000, trường URL, textarea nhiều dòng và yêu cầu thêm. Tên sản phẩm được điền sẵn. |
| Trường bắt buộc | Bấm tạo khi thiếu dữ liệu bị chặn, không gửi POST tạo run. |
| Tạo run và idempotency | Request đầu tạo #12. Gửi lại đúng body/header idempotency vẫn trả #12, không tạo run AI thứ hai. |
| Polling | Nhìn thấy queued/running và tiến độ các bước. Đóng modal dừng phát request poll. |
| Khôi phục sau reload | Banner và con trỏ run vẫn là #12; mở banner tiếp tục theo dõi. |
| Quyền REST thật | Không đăng nhập nhận 401; nonce sai nhận 403. |
| Tải kết quả gặp lỗi | Cố ý thay một GET thành run ID không khớp sản phẩm: REST trả 403; modal hiện thông báo và hành động Bỏ run/Tạo lại. Đóng/mở lại modal gọi đúng run và phục hồi preview. Không tạo thêm công việc AI. |
| Preview | Đủ mô tả dài/ngắn, SEO, nguồn và cảnh báo; preview chưa làm đổi nội dung lưu trong database. |
| Điền | Hai request sanitize phía WordPress thành công trước khi điền. Cả TinyMCE và textarea của mô tả dài/ngắn khớp nội dung; hai input Yoast khớp kết quả AI. |
| Con trỏ run sau Điền | DELETE gửi kèm run_id, thành công; bảng run không còn con trỏ cho sản phẩm, banner mất, nút Điền bị vô hiệu hóa. |
| Chưa lưu sau Điền | Query database xác nhận mô tả dài/ngắn gốc và meta Yoast vẫn chưa đổi. |
| Lưu sản phẩm | Bấm Save Draft qua giao diện WordPress thật. Tải lại vẫn đúng hai mô tả và hai trường Yoast; sản phẩm giữ trạng thái draft. |
| Đối chiếu database | Query trực tiếp và WooCommerce REST đều xác nhận nội dung, SEO title, meta description đã lưu đúng; không còn con trỏ run. |
| Preview storefront | WooCommerce hiển thị mô tả dài/ngắn; HTML title và meta description đúng dữ liệu Yoast. Bài AI có 5 H2/10 H3; theme thêm tiêu đề tab Description riêng. |
| Lần nhập tiếp theo | Sau khi Điền và lưu, nút Content AI mở lại form tạo mới được. Không gửi thêm POST tạo run. |

WordPress/TinyMCE thay đổi cách xuống dòng và định dạng thẻ đoạn giữa textarea, nội dung lưu và nội dung hiển thị. Đã so sánh nội dung hiển thị, các đoạn/heading và metadata; không dùng so sánh chuỗi HTML nguyên bản để kết luận mất nội dung.

## Phạm vi

Đây là tích hợp thật trên WordPress test riêng với API/model/worker thật, không phải trên website WooCommerce của khách hàng. Lỗi GET không khớp run được chủ động đưa vào một request để kiểm tra giao diện xử lý lỗi; dữ liệu tạo bài và kết quả lưu không được giả lập. Các tình huống XSS độc hại, lỗi mạng liên tiếp, cancelled/failed và ghi DB đồng thời có bộ hồi quy riêng (`product-admin.html`, `wordpress.php`) đã chạy ở lượt sửa trước.

Không commit, phát hành plugin hoặc publish sản phẩm trong lượt kiểm thử này. Chưa kiểm thử riêng Rank Math hoặc những phiên bản WordPress/WooCommerce khác.

## Bổ sung: giao diện suy nghĩ, polling và editor mặc định

Sau khi chỉnh giao diện chờ và polling:

- 16 tình huống hồi quy UI đã qua. Kiểm tra nhịp poll vẫn 3 giây sau 30 response thành công, 15 giây khi tab ở nền, quay lại kiểm tra ngay, backoff chỉ khi lỗi và không có hai request poll chạy đồng thời khi đổi tab hoặc đóng/mở modal.
- Trên trang WordPress thật, đã xem trạng thái chờ với ngôi sao AI xoay, ba chấm nhấp nháy, thanh hoạt động và nhãn bước 3/5. Trạng thái chạy dùng dữ liệu preview có kiểm soát; không tạo thêm job AI. CSS có nhánh `prefers-reduced-motion` để tắt animation.
- Đã tắt Yoast và đặt `rich_editing=false` cho tài khoản WordPress test, xác nhận trang sửa sản phẩm không có `window.tinymce`, không có input Yoast/Rank Math, chỉ có editor Text/textarea mặc định.
- Tạo sản phẩm nháp test ID `16`, gắn kết quả thật sẵn có của run #12 để kiểm tra riêng khả năng điền/lưu mà không gọi model lại. Request lấy kết quả và sanitize vẫn dùng Public API/WordPress thật.
- Hai checkbox SEO bị vô hiệu hóa. Điền mô tả dài/ngắn vào textarea thành công; database vẫn giữ nội dung gốc trước thao tác Save Draft.
- Save Draft, tải lại trang và đọc WooCommerce REST xác nhận hai mô tả được lưu đúng; không tạo meta Yoast khi plugin không hoạt động và không báo lỗi vì thiếu TinyMCE/SEO.
- Đã bật lại Yoast và khôi phục Visual editor cho môi trường test sau khi kiểm tra. Sản phẩm test vẫn là draft.

Phạm vi hỗ trợ vẫn là WooCommerce Classic editor, gồm Visual/TinyMCE và Text/textarea. WooCommerce block product editor và page builder thay thế `#content`/`#excerpt` chưa nằm trong tích hợp này.
