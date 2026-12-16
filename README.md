# Royal Nails & Spa — Booking website

Website booking không dùng hình ảnh, thiết kế theo menu màu kem/vàng champagne. Frontend dùng HTML, CSS và JavaScript; một API PHP nhỏ lưu lịch và bảo vệ Telegram Bot Token trên cPanel.

## Chạy thử trên máy

Yêu cầu PHP 8.0+:

```bash
copy config.example.php config.php
php -S localhost:8080
```

Mở `http://localhost:8080`. Trang quản trị: `http://localhost:8080/admin.html`.

## Đưa lên cPanel

1. Trong File Manager, upload toàn bộ nội dung dự án vào `public_html` (hoặc thư mục domain).
2. Đổi tên `config.example.php` thành `config.php`.
3. Sửa `config.php`: đặt mật khẩu admin mạnh, Telegram Bot Token và Chat ID.
4. Đặt PHP version 8.0 trở lên trong **MultiPHP Manager**.
5. Đảm bảo thư mục `data` có quyền ghi (`755`; một số host có thể cần `775`). Không đặt `777` nếu không bắt buộc.
6. Bật SSL/HTTPS và thử tạo một booking thật.

Khi deploy bằng `.cpanel.yml` của dự án này, vị trí đúng là `/home/nailstud/public_html/config.php`, cùng cấp với `api.php`. Không đặt file ở `public_html/api/config.php`. Các lần deploy sau không ghi đè `config.php`, `data/bookings.json`, `data/services.json`, `data/categories.json` hoặc `data/settings.json` đang dùng trên server.

`config.php` không được commit lên Git. `.htaccess` ở thư mục gốc và `data/.htaccess` chặn truy cập trực tiếp vào cấu hình, JSON và file backup.

Các tùy chọn bảo mật trong `config.php`:

```php
'session_idle_timeout' => 1800,     // 30 phút không hoạt động
'session_absolute_timeout' => 28800, // tối đa 8 giờ
'login_max_attempts' => 5,
'login_lockout_seconds' => 900,
'booking_max_submissions' => 5,
'booking_rate_window' => 600,
```

## Kết nối Telegram

1. Nhắn `@BotFather`, tạo bot bằng `/newbot`, lấy token.
2. Thêm bot vào group nhận booking (hoặc nhắn trực tiếp cho bot).
3. Gửi một tin nhắn trong group, sau đó mở `https://api.telegram.org/bot<TOKEN>/getUpdates` để lấy `chat.id`.
4. Điền token/chat ID trong `config.php`.

## Luồng khách hàng

`Chọn dịch vụ theo danh mục → Chọn ngày → Chọn giờ → Điền thông tin → Kiểm tra và gửi yêu cầu`

Các dịch vụ đã chọn được lưu trong trang **Your selection** riêng. Khách có thể mở trang này từ tab **Selected** ở thanh điều hướng phía dưới, xóa dịch vụ rồi quay lại đúng bước booking đang thực hiện mà không mất dữ liệu.

Thanh điều hướng dạng mobile app được cố định phía dưới với ba tab **Services**, **Selected** và **Contact**. Icon sử dụng `morphicons` với dữ liệu icon Lucide, có spring morph animation khi đổi trạng thái; tab Selected có badge số dịch vụ đã lưu. Chạy `npm run build:icons` sau khi sửa `assets/js/morph-nav.source.js` để tạo bundle tĩnh `assets/js/morph-nav.js` cho cPanel.

Giao diện được tối ưu theo phong cách native mobile app: card bo tròn, salon profile card, lịch chọn ngày dạng ngang, time slot dạng chip và CTA lớn. Website là PWA cài được lên màn hình chính, có app icon, routing SPA, lưu booking nháp trong 30 ngày và cache giao diện cơ bản để mở khi mất mạng. Gửi booking vẫn yêu cầu kết nối mạng.

Visual system sử dụng glassmorphism theo hướng tối giản: một app shell kính lớn, nền gradient mềm, viền sáng và blur; các section liên kết bằng khoảng trắng thay vì chia thành nhiều card có box shadow. Shadow chỉ được dùng có chủ đích cho app shell, CTA và thanh điều hướng.

Mỗi khung 30 phút có thể nhận nhiều booking. Booking mới được lưu nguyên tử vào `data/bookings.json`, file `data/bookings.backup.json` giữ phiên bản gần nhất trước mỗi thay đổi, và thông báo được gửi qua Telegram.

Admin gồm `admin.html` để xem và xử lý lịch, `admin-services.html` để quản lý category/dịch vụ và bật tắt dịch vụ trực tuyến, `admin-settings.html` để cập nhật thông tin liên hệ, giờ mở cửa và ngày nghỉ đột xuất, cùng `admin-data.html` để kiểm tra trạng thái file dữ liệu, backup và dung lượng database booking. Website khách và API đặt lịch đọc trực tiếp `data/settings.json`, nên ngày đóng cửa và khung giờ đặt lịch thay đổi ngay sau khi lưu.

Trang Data & Storage đo dung lượng `data/bookings.json` theo ngưỡng vận hành JSON an toàn, mặc định 20 MB. Có thể đổi ngưỡng bằng `booking_json_soft_limit_mb` trong `config.php`; Admin cảnh báo từ 70% và chuyển sang mức nghiêm trọng từ 90%. Đây là ngưỡng vận hành của ứng dụng, không phải quota ổ đĩa cPanel.

## Lưu ý vận hành

- Giá có dấu `+` là giá ước tính; tiệm xác nhận giá cuối cùng.
- Giờ mở cửa và ngày nghỉ được cấu hình trong trang Settings; các thay đổi áp dụng cho lịch chọn ngày và khung giờ đặt của khách.
- Giờ đặt phải cách hiện tại tối thiểu một giờ và được mở trước 90 ngày.
- Hệ thống cho phép đặt trùng giờ theo quy trình vận hành hiện tại của tiệm.
