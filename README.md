# Shop Hoa Tươi với bốn cơ sở dữ liệu NoSQL

Đồ án Laravel 13 quản lý cửa hàng hoa, đơn hàng và phân tích hành vi. Bản học thuật dùng dữ liệu mô phỏng `academic-2026-12-12.1`. Chạy từ thư mục gốc của nhánh [feat/nosql-srs-completion](https://github.com/luan2311/shop-hoatuoi/tree/feat/nosql-srs-completion) hoặc từ `01_SOURCE_CODE` trong gói bàn giao.

## Chạy trên Windows

Chuẩn bị PowerShell 7.4 trở lên, Docker Desktop dùng Linux containers, Docker Compose hỗ trợ `!override`, PHP 8.3 có MongoDB và DOM, Composer 2, Node.js 22.22 và npm 10 hoặc phiên bản tương thích với lockfile. Kiểm tra `php --ri mongodb` trong cùng cửa sổ PowerShell. Lần đầu cần Internet để tải các gói và image.

```powershell
pwsh -NoProfile -File scripts/handoff/SETUP.ps1
pwsh -NoProfile -File scripts/handoff/START_DEMO.ps1
```

SETUP tạo profile `flower-handoff-member`, cài phụ thuộc, build giao diện và nhập bốn tệp vào các kho trống. Importer kiểm SHA-256 và từ chối ghi đè. Chỉ chạy SETUP cho bộ mới. Những lần sau dùng START_DEMO. Giữ cửa sổ này mở để máy chủ web và scheduler tiếp tục chạy.

Mở [cửa hàng](http://127.0.0.1:28107/) hoặc [Analytics](http://127.0.0.1:28107/admin/nosql). Đăng nhập bằng `academic_01` cho khách và `academic_admin` cho quản trị viên. Mật khẩu do SETUP sinh riêng, lưu cục bộ trong `.runtime/flower-handoff-member/private.env`. Giữ kín tệp này cùng với volume của profile.

Trong cửa sổ PowerShell thứ hai, chạy lệnh kiểm tra khi website đang mở. Chạy lệnh dừng khi kết thúc buổi demo.

```powershell
pwsh -NoProfile -File scripts/handoff/HEALTH_CHECK.ps1
pwsh -NoProfile -File scripts/handoff/STOP_DEMO.ps1
```

Nếu cổng đã dùng, chọn tên bắt đầu bằng `flower-handoff-` và dải cổng riêng khi SETUP bằng `-ProjectName` và `-BasePort`. Truyền cùng ProjectName cho các lệnh sau. Xem cổng thực tế trong `.runtime/<project>/profile.json`.

## Luồng dữ liệu và cổng mặc định

| Kho | Dữ liệu và trách nhiệm | Kết nối 127.0.0.1 |
|---|---|---|
| MongoDB | Nguồn chuẩn cho tài khoản, sản phẩm, tồn kho, đơn, voucher và doanh thu | 28100 · replica set tienRS · shop_hoatuoi_nosql_academic |
| Redis | Phiên, giới hạn yêu cầu, OTP HMAC, cache và bảng xếp hạng bán chạy | 28101 · DB 0 · flower:academic: |
| Cassandra | Nhật ký, dòng thời gian, lượt xem, tìm kiếm và lượng bán | 28102 · flower_analytics · flower_app |
| Neo4j | Quan hệ người mua, đơn hàng, sản phẩm, yêu thích và mua kèm | [Browser](http://127.0.0.1:28103/browser/) · Bolt 28104 · neo4j |

Laravel ghi đơn và sự kiện đồng bộ trong cùng giao dịch MongoDB. Scheduler chạy worker outbox. Worker ghi nhận từng đích đã nhận, thử lại đích lỗi theo khoảng chờ tăng dần và đưa sự kiện lỗi lần thứ 10 vào hàng chờ xử lý thủ công. Xem trạng thái tại Analytics và [nhật ký](http://127.0.0.1:28107/admin/nosql/audit). Bridge nội bộ dùng cổng 28105. Mailpit dùng SMTP 28106 và [hộp thư thử](http://127.0.0.1:28111/). Dải 28108–28110 dành cho worker web và SSE.

Doanh thu nhóm theo ngày tạo đơn Completed ở Việt Nam. Xếp hạng bán chạy dùng ngày và tháng hoàn tất theo UTC. Lúc 00 giờ Việt Nam, ngày UTC vẫn là ngày trước đó. Đối chiếu theo từng quy tắc trước khi kết luận có chênh lệch.

## Bộ dữ liệu và 40 truy vấn

| Tệp trong [database/handoff](database/handoff) | Dữ liệu ban đầu |
|---|---|
| `01_MongoDB_Data.js` | 13 collection, 2.023 tài liệu, gồm 80 sản phẩm và 210 đơn |
| `02_Redis_Data.redis` | 829 khóa thuộc 5 kiểu, số khóa thay đổi theo TTL |
| `03_Cassandra_Data.cql` | 10 bảng, 4.626 dòng |
| `04_Neo4j_Data.cypher` | 331 nút, 1.516 quan hệ |

Xem [hướng dẫn import và kiểm tra dữ liệu](database/handoff/README_IMPORT_VI.md). Chạy `scripts/handoff/VERIFY_DATA.ps1` ngay sau import để đối chiếu trạng thái ban đầu. Sau khi demo tạo thêm đơn, số đếm có thể thay đổi.

[Danh mục thực hành](database/nosql/queries/handoff) có 10 truy vấn cho mỗi kho. Thực hành trên profile thử riêng. Một số ca tạo và xóa dữ liệu thử. Mỗi ca có lệnh và kết quả trong Query_Catalog của bộ hồ sơ.

## Nghiệm thu kỹ thuật tại máy phát triển

Đạt 21/21 FR, 15/15 NFR, 10/10 BR và 16/16 UAT. Hồi quy có 253 phương thức PHP đạt với 4.052 assertions, 20/20 ca JavaScript và 40/40 truy vấn native. Bốn kho hoạt động, pending và failed đều bằng 0. UAT và cài sạch cùng máy dùng lại kết quả còn hiệu lực.

Xem [biên bản nghiệm thu](docs/nosql/NOSQL_FINAL_ACCEPTANCE.md), [truy vết 17 FR Must](docs/nosql/closure/TRACE.md) và [dữ liệu xuất](docs/nosql/NOSQL_FINAL_DATA_EXPORT.md). Nghiệm thu máy vật lý thứ hai, quyết định của nhóm và phê duyệt học thuật được theo dõi riêng.
