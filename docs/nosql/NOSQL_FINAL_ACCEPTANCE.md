# Nghiệm thu bàn giao Shop Hoa Tươi

Ngày 12/12/2026. Baseline ứng dụng `9b9489f`. Trạng thái kỹ thuật **PARTIAL**, học thuật **CHỜ XÁC NHẬN**, máy vật lý độc lập **CHƯA CHẠY**. Hồ sơ bàn giao dữ liệu dùng `academic-2026-12-12.1`. Các kết quả mới có trong `evidence/nosql-final/`.

| Gate | Phạm vi | Kết quả |
|---|---|---|
| FINAL-01 | 21 FR | 19/21 theo NOSQL-08. FR-018 và FR-020 còn thiếu kiểm chứng đủ phạm vi. |
| FINAL-02 | 15 NFR | 11/15 theo NOSQL-08. SEC-02, SEC-05, UX-02 và MAINT-01 còn PARTIAL. |
| FINAL-03 | 16 UAT | 16/16 theo bằng chứng NOSQL-08. BR có 7/10 PASS, BR-06 đến BR-08 còn PARTIAL. |
| FINAL-04 | PHP regression | PASS 243/243 phương thức khác nhau, 3.577 assertions, không lỗi hoặc skip sau khi chạy lại một fixture. |
| FINAL-05 | JavaScript | PASS 19/19. Production build đạt trong SETUP trên thư mục cài sạch. |
| FINAL-06 | Truy vấn native | PASS 40/40 trên stack import mới. Bộ chạy làm việc trên fixture QA tách namespaces và dọn fixture phát sinh. |
| FINAL-07 | Bốn kho | PASS trên Compose QA. MongoDB 8.0.40, Redis 7.4.12, Cassandra 4.1.12, Neo4j 5.26.35. |
| FINAL-08 | Bốn tệp dữ liệu | FOUR_DATABASE_EXPORT_PASS. Bốn tệp native và checksum trong `database/handoff`. |
| FINAL-09 | Import | FOUR_DATABASE_IMPORT_PASS. Redis pipe 0 lỗi. Import lần hai bị từ chối; chạy lại Verify Data xác nhận số đếm không đổi. |
| FINAL-10 | Nhất quán chéo | CROSS_DATABASE_CONSISTENCY_PASS. MongoDB khớp đủ 14 kỳ Redis, 209 dòng sales Cassandra, 335 dòng CONTAINS Neo4j, revision và ledger. |
| FINAL-11 | Cài sạch | CLEAN_INSTALL_SAME_HOST_PASS. Composer/npm cài từ lockfile trong thư mục mới không dùng .env gốc. Import đúng checksum vào volume riêng mới, sau đó website hoạt động. |
| FINAL-12 | Checkout E2E | PASS cho đăng nhập khách/Admin, ảnh sản phẩm, tìm kiếm, giỏ, checkout COD, SSE và chuyển đơn đến Completed. |
| FINAL-13 | Scheduler / outbox | PASS. Sau thao tác checkout, Cassandra có đủ 4 trạng thái và audit đăng nhập, pending 0 / failed 0. |
| FINAL-14 | An toàn và secret | Gitleaks không phát hiện secret trong 12 commit đã rà. Năm cảnh báo staging đều là mã SHA-256 xác định của wishlist tổng hợp. So sánh giá trị xác thực hiện hành không có khớp. Composer audit không có advisory. |
| FINAL-15 | Word/PDF | PASS. Báo cáo 98 trang, giữ 2 bìa gốc, 8 chương và 21 đặc tả FR. Word cập nhật mục lục, danh mục hình và tham chiếu trang của danh mục bảng. Catalog có lệnh và kết quả 40 ca. |
| FINAL-16 | ZIP bàn giao | Ghi theo kết quả kiểm CRC và SHA-256. |
| FINAL-17 | GitHub push | Ghi trong NOSQL_FINAL_GITHUB_RELEASE.md. |
| FINAL-18 | GitHub clone | Ghi trong NOSQL_FINAL_GITHUB_RELEASE.md. |
| FINAL-19 | Demo | Kiểm health riêng của QA và stack demo hiện có. |
| FINAL-20 | Hướng dẫn | Có hướng dẫn setup, import, host/port, chạy web, demo và kiểm máy độc lập. |

## Phạm vi còn mở

- FR-018 có đối soát doanh số và lượt xem trên bộ import. Kết quả chưa bao phủ một kịch bản Analytics xuyên hai sự cố rồi phục hồi trên cùng dữ liệu.
- FR-020 và SEC-02 có bằng chứng audit và canary từ NOSQL-08. Chưa có ma trận một lượt chạy cho toàn bộ loại hành động, retention, lọc và phân trang cùng canary xác thực.
- SEC-05, UX-02 và MAINT-01 giữ trạng thái cũ. Không dùng kết quả của một nhóm test để suy rộng sang toàn bộ tiêu chí.
- 10 TBD và 6 DEC cần trưởng nhóm xác nhận. SDS và rubric chờ giảng viên. Không có tag technical freeze khi còn PARTIAL.

Phục hồi 4/4 thuộc lượt NOSQL-07B. Tái lập Redis/Neo4j và xác thực bản restore Cassandra có bằng chứng NOSQL-08. Các lượt đó không thay thế kiểm import native mới.

Lượt regression đầu phát hiện thiếu hai manifest ảnh trong danh sách copy source thử và biến database môi trường chưa chỉ đến database test. Source phát hành đã bổ sung hai manifest. Sau khi chạy với tên database thử và chạy lại test manifest cuối, kết quả mới có 243/243 phương thức đạt. Kiểm mã và cấu hình cũng ghi Composer validate đạt, Composer audit không có advisory và JavaScript đạt 19/19.
