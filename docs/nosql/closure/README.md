# Phạm vi kiểm thử QA

Lượt kiểm chạy trong project Docker riêng flower-handoff-finalqa3 ở dải cổng 28200, tách biệt demo. Bốn kho đã được nạp dữ liệu theo SETUP. Các ca mất dịch vụ thực sự dừng và khôi phục container. Chỉ dùng project QA tách biệt. Không dùng tên QA cho môi trường demo.

- Nạp Common.ps1, Get-HandoffProfile và Set-HandoffEnvironment từ scripts/handoff trong một cửa sổ PowerShell dành riêng cho QA. Dùng profile được tạo bởi SETUP. Không ghi nội dung private.env ra console.
- Tạo bản sao phpunit.xml cục bộ ở thư mục gốc. Đổi giá trị MONGODB_URI trong bản sao thành URI MongoDB của profile vì thuộc tính force trong XML ghi đè môi trường. Giữ tên shop_hoatuoi_test_db ở cả XML và môi trường, APP_ENV=testing, SESSION_DRIVER=array, MAIL_MAILER=array, LOG_CHANNEL=single. Đặt AN_MONGODB_TESTS=1, NOSQL_INTEGRATION_TEST=1, NOSQL_OUTAGE_TEST=1. NOSQL_TEST_COMPOSE_ENV_FILE và NOSQL_TEST_COMPOSE_OVERRIDE trỏ tới private.env và ports.yml của profile. NOSQL_REDIS_PREFIX dùng closure: kèm mã ngẫu nhiên mới và dấu hai chấm cuối.
- Lượt chính đặt NOSQL_ENABLED, NOSQL_STRICT_SRS và NOSQL_CLOSURE_TEST thành false. Chạy php vendor/bin/phpunit với bản sao cấu hình, --exclude-filter NoSqlClosureTest và --log-junit tại đường dẫn riêng.
- Lượt strict đặt ba cờ trên thành true, dùng prefix mới và --filter NoSqlClosureTest. Test OTP dùng máy chủ SMTP của Mailpit. Lượt affected chạy lại các lớp bị ảnh hưởng trên cấu hình chính. php.json gộp theo lớp và tên ca, lấy lượt cuối.
- Với JavaScript, chạy node --test tests/JavaScript/*.test.cjs. Để kiểm Chrome, nạp lại môi trường handoff của QA, để trống cổng web, đặt NOSQL_PLAYWRIGHT trỏ tới thư viện Playwright đã cài và QA_REPORT_DIR trỏ tới thư mục kết quả cục bộ. Chạy node scripts/nosql-closure-browser.cjs. Kịch bản khởi chạy máy chủ PHP tạm trong thư mục public rồi đóng nó.
- Để kiểm truy vấn trực tiếp, đặt NOSQL_NATIVE_EVIDENCE_FILE tới tệp kết quả cục bộ. Chạy python scripts/nosql07-native.py. Tệp native.json chỉ giữ trạng thái từng mã. Kết quả đầy đủ có trong hồ sơ ngoài Git.

Xem [bảng truy vết](TRACE.md). Không sử dụng JUnit thô, cookie hay nội dung hộp thư làm bằng chứng công khai.
