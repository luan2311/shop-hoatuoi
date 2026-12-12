# Nhập dữ liệu học thuật Shop Hoa Tươi

Bốn tệp native trong cùng thư mục tạo bộ dữ liệu `academic-2026-12-12.1`. Dùng các tệp cùng bản manifest, giữ nguyên checksum. Bộ xuất giữ kiểu BSON và chỉ mục từ bộ seed Laravel. MongoDB là nguồn nghiệp vụ của bộ dữ liệu. Redis, Cassandra và Neo4j dùng cùng mã người dùng, mã hoa và mã đơn.

## Thiết lập trên Windows

Cần Docker Desktop chạy Linux containers, Docker Compose hỗ trợ `!override`, PowerShell 7.4+, PHP 8.3 có extension MongoDB, Composer và Node/npm. Chạy từ thư mục clone bằng PowerShell 7.

```powershell
pwsh -NoProfile -File scripts/handoff/SETUP.ps1
pwsh -NoProfile -File scripts/handoff/START_DEMO.ps1
```

Mặc định website ở `http://127.0.0.1:28107/`. Admin Analytics ở `http://127.0.0.1:28107/admin/nosql`. Tài khoản là `academic_admin` và `academic_01`. Đọc mật khẩu của hai tài khoản trong `.runtime/flower-handoff-member/private.env` trên máy đã setup. Mỗi profile tạo giá trị riêng.

## Import và xác minh

`SETUP.ps1` gọi importer ngay sau khi stack sẵn sàng. Khi dùng gói dữ liệu riêng, giải nén vào `database/handoff` của source tương ứng trước khi setup.

| Tệp | Công cụ | Đích mặc định |
|---|---|---|
| 01_MongoDB_Data.js | mongosh chạy JavaScript có BSON Extended JSON | Database `shop_hoatuoi_nosql_academic`, cổng host 28100 |
| 02_Redis_Data.redis | Trình import chuyển lệnh ASCII thành RESP và dùng `redis-cli --pipe` | DB 0, prefix `flower:academic:`, cổng 28101 |
| 03_Cassandra_Data.cql | cqlsh bằng role schema `flower_operator`, role ứng dụng `flower_app` dùng để đọc/ghi nghiệp vụ | Keyspace `flower_analytics`, cổng 28102 |
| 04_Neo4j_Data.cypher | cypher-shell | Database `neo4j`, HTTP 28103, Bolt 28104 |

Importer kiểm SHA-256, tên Compose, MongoDB trống, Redis DB 0 trống, Cassandra có schema trống và Neo4j chưa có node. Nếu import bị ngắt sau khi một đích đã có dữ liệu, chọn profile và dải cổng mới khi chạy lại. Dữ liệu đã nhập được giữ lại để kiểm tra. Lịch sử tổng hợp mang trạng thái hoàn tất để Analytics đọc lượt xem, với số sự kiện outbox đang chờ bằng 0.

```powershell
pwsh -NoProfile -File scripts/handoff/VERIFY_DATA.ps1
pwsh -NoProfile -File scripts/handoff/HEALTH_CHECK.ps1
pwsh -NoProfile -File scripts/handoff/STOP_DEMO.ps1
```

`VERIFY_DATA.ps1` kiểm snapshot trước khi tạo thêm đơn hoặc sự kiện. Khi đã thực hành ghi, dùng Health Check để kiểm tra hệ thống và xem số liệu mới qua các client. Khi đụng cổng, chạy setup với `-ProjectName flower-handoff-tenban -BasePort 28300`, rồi truyền cùng `-ProjectName` khi chạy các script khác. Mọi kết nối Docker được công bố ở loopback.

Mốc dữ liệu xuất dùng UTC. TTL của snapshot học tập bắt đầu lúc import. Kho dữ liệu giữ voucher và ledger trong MongoDB. Redis không nhập khóa đặt chỗ voucher. Chỉ hai tài khoản demo được thiết lập mật khẩu đăng nhập khi cài. Không chia sẻ file xác thực cục bộ.
