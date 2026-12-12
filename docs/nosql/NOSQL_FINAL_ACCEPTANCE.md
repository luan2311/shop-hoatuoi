# Nghiệm thu kỹ thuật Shop Hoa Tươi

**LOCAL_TECHNICAL_ACCEPTANCE_PASS** · 12/12/2026 · Windows · nhánh feat/nosql-srs-completion · mốc đầu d617e6b.

| Phạm vi | Kết quả | Bằng chứng |
|---|---|---|
| Chức năng | 21/21 | FR-018 và FR-020 kiểm mới, 19 FR đã đạt ở bản trước |
| Phi chức năng | 15/15 | Bốn tiêu chí kiểm mới, 11 tiêu chí đã đạt |
| Quy tắc nghiệp vụ | 10/10 | BR-06 đến BR-08 kiểm mới |
| UAT | 16/16 | Kế thừa kết quả NOSQL-08, các luồng thay đổi được kiểm lại riêng |
| PHPUnit | 253/253, 4.052 assertions | [Danh sách kết quả](closure/php.json) và [truy vết 17 FR Must](closure/TRACE.md) |
| JavaScript và Chrome | 20/20, 13 kiểm tra tương tác | [Node](closure/js.txt) và [Chrome](closure/ux.json) |
| Truy vấn native | 40/40 | [Mã ca theo kho](closure/native.json) |
| Bốn kho | 4/4, pending 0 và failed 0 | [Trạng thái sau hồi quy](closure/qa-status.txt) |

Lượt chính đạt 248 test, lượt tích hợp SRS đạt 4 test. Sau khi sửa các biểu mẫu, chạy lại 65 ca liên quan gồm 1 ca mới. Tính theo lớp và tên phương thức, mỗi ca chỉ tính một lần với kết quả cuối. Không có lỗi, thất bại hoặc bỏ qua trong các lượt tổng hợp. Bằng chứng Chrome ghi số lượt kiểm tra trường trên các trang, có tính trường xuất hiện nhiều lần.

## Các tiêu chí đã kiểm bổ sung

- **FR-018** · Đơn 3 sản phẩm ghi 1.050.000 đồng theo ngày Việt Nam. Điểm ngày và tháng UTC, lượt xem và từ khóa đều bằng 3 trước và sau mỗi lần phục hồi Redis, Cassandra và replay.
- **FR-020** · Hai lần sai rồi đúng ghi đúng thứ tự. Đối chiếu 21 thao tác quản trị và liên hệ, lọc người, ngày, tháng và hành động. Phân trang 50 + 6, TTL và replay đạt.
- **BR-06** · BCrypt cost 12 và HMAC-SHA-256 khớp. Không thấy giá trị xác thực thử trong log, outbox, Cassandra hoặc Neo4j.
- **BR-07** · Tự khóa, tự hạ quyền và tự xóa bị chặn. Hai tiến trình khóa chéo nhận 302 và 403. Còn đúng một Admin hoạt động.
- **BR-08** · Tạo tin thành công khi Cassandra dừng. Lỗi audit xuất hiện trong log và số đếm retry. Sau phục hồi, sự kiện được giao đúng một lần.
- **NFR-SEC-02** · BCrypt cost 12, OTP HMAC và đổi ID phiên đạt. Rà các giá trị thử ở log ứng dụng, 5 dịch vụ, outbox, 10 bảng và thuộc tính đồ thị.
- **NFR-SEC-05** · Từ chối mảng, bộ lọc, ObjectId và số sai miền. Kiểm tìm kiếm, lọc HTML, CQL chuẩn bị trước và Cypher truyền tham số.
- **NFR-UX-02** · Chrome kiểm 91 lượt trường nhập trên 25 lượt mở trang. Tab, Shift+Tab, Enter, Escape, trả focus, lỗi trường, trạng thái tải, rỗng và nhãn chữ đều đạt.
- **NFR-MAINT-01** · Đã nối 17 FR Must với 67 dòng đối chiếu tệp và phương thức PHPUnit. MongoDB dùng database thử riêng, ba kho còn lại thuộc Compose QA.

## Phạm vi và cách đối chiếu

- Kiểm thử chạy trên Compose flower-handoff-finalqa3. MongoDB dùng UsesMongoDatabase hoặc database riêng của bộ Products. Redis có prefix riêng theo lượt. Chỉ dừng dịch vụ của QA khi kiểm lỗi. Khi Redis dừng, phép đo doanh thu kiểm tầng xử lý đã xác thực bằng session thử trong bộ nhớ. Profile web dùng Redis vẫn cần dịch vụ phiên để đăng nhập.
- FR-018 dùng một đơn Completed, ngày tạo lúc 17 giờ UTC, tức 0 giờ ngày tiếp theo tại Việt Nam. Thời điểm hoàn tất thử đặt ở giây cuối tháng UTC. Kiểm biên 366 ngày, đảo ngày, replay, top lượt xem, từ khóa và lượng bán 7 ngày. Cả hai lượt khôi phục đều có đối soát lại.
- FR-020 dùng Mailpit, BCrypt cost 12, HMAC-SHA-256 và kiểm OTP dùng một lần. Audit ghi bằng logged batch trên bốn bảng. Đã đọc TTL thực trong khoảng 180 ngày trừ 120 giây đến 180 ngày. Kiểm hết hạn bằng TTL 4 giây trên một sự kiện thử, kể cả sau replay. Quyết định chính thức về thời hạn lưu thuộc TBD-04.
- Hai tiến trình PHP đồng thời gọi thao tác khóa chéo trên hai tài khoản thử. Một lần chuyển hướng thành công, một lần bị từ chối. Không dùng tài khoản thật cho phép thử này.
- Quy trình kiểm tra đầu vào bao gồm kiểu mảng và cấu trúc toán tử, ObjectId, sort, lọc, tìm kiếm, giới hạn giá, tồn và số lượng. Nội dung bài viết chỉ xuất thẻ định dạng được phép với văn bản đã escape. Giá trị có dấu nháy được CQL và Cypher đọc như dữ liệu.

## Bộ dữ liệu và kết quả kế thừa

Giữ academic-2026-12-12.1. Cả bốn SHA-256 trong database/handoff/SHA256SUMS.txt khớp bản đã nhập. Không đổi schema hoặc hợp đồng xuất. FOUR_DATABASE_EXPORT_PASS, FOUR_DATABASE_IMPORT_PASS, CROSS_DATABASE_CONSISTENCY_PASS và CLEAN_INSTALL_SAME_HOST_PASS giữ bằng chứng của d617e6b. Phép thử checkout, SSE, scheduler và cài sạch thuộc lượt bàn giao đó. Restore bốn kho thuộc NOSQL-07B.

## Phần cần xác nhận riêng

Còn 10 TBD và 6 DEC chờ trưởng nhóm. SDS và rubric chờ giảng viên. Chưa chạy trên máy vật lý thứ hai. Kết luận trên chỉ áp dụng cho nghiệm thu kỹ thuật cục bộ.
