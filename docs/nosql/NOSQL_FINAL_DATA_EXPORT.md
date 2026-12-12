# Bộ dữ liệu học thuật di động Shop Hoa Tươi

Bộ `academic-2026-12-12.1` lấy từ hàm seed của source `9b9489f` trên MongoDB cô lập. Bộ nhập tạo 80 sản phẩm từ catalog được phép dùng, 5 danh mục, 31 tài khoản tổng hợp, 210 đơn và 2 voucher. Có thêm 5 wishlist, một lần dùng voucher với ledger khớp đơn, mẫu audit và tìm kiếm tổng hợp. Các nhóm dữ liệu nhân bản dùng cùng mã sản phẩm, khách, đơn, ngày UTC và event ID.

| Tệp | Vai trò |
|---|---|
| `01_MongoDB_Data.js` | BSON Extended JSON, validators, indexes, collections và dữ liệu nghiệp vụ. Kiểm tên database, xác nhận chế độ import và từ chối collection đã có. |
| `02_Redis_Data.redis` | Lệnh Redis native cho lượt xem, danh sách xem gần đây, thứ hạng ngày/tháng, set chống đếm trùng và Hash metrics. Importer chuyển sang RESP trước khi gọi redis-cli. |
| `03_Cassandra_Data.cql` | Tạo keyspace học thuật và 10 bảng. Dữ liệu được ghi theo đúng khóa phân vùng, khóa sắp xếp và mốc UTC. |
| `04_Neo4j_Data.cypher` | Constraints, mã định danh và cạnh với `MERGE`, số lượng của CONTAINS và revision wishlist. |

`DATASET_MANIFEST.json` ghi số lượng, kích thước, SHA-256, mốc UTC và quy tắc lưu giữ. Lệnh import kiểm SHA-256 trước khi ghi. `VERIFY_DATA.ps1` đối chiếu ledger, doanh số ngày/tháng và dòng đơn trong graph với MongoDB.

Tài khoản tách khỏi thông tin xác thực máy. Importer đặt hai mật khẩu demo sinh riêng cho mỗi profile. Giá trị trong phiên, OTP, checkout lock, voucher reservation và outbox đang xử lý nằm ngoài snapshot. TTL của fixture di động được áp dụng khi import. Log và backup vận hành vẫn nằm bên ngoài bộ bàn giao.

Chạy `scripts/handoff/SETUP.ps1` từ source tương ứng. Các cổng học thuật được cấp theo `-BasePort`. Đích có dữ liệu bị từ chối trước khi import. Nếu một lần import bị ngắt giữa chừng, giữ đích đó để chẩn đoán và chạy lại ở một profile mới.
