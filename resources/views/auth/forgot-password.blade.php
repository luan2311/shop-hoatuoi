@extends('layouts.app')

@section('title', 'Quên mật khẩu - Góc Hoa Xinh')

@section('content')
<div class="bg-gray py-4">
    <section class="section">
        <div class="container">
            <div class="page_login">
                <div class="row justify-content-center">
                    <div class="col-lg-5 col-md-7 col-sm-10 col-12 account-animate">
                        <div class="page-login pagecustome clearfix">
                            <div class="wpx">
                                <h1 class="title_heads a-center">
                                    <span>Quên mật khẩu</span>
                                </h1>

                                <p class="text-muted text-center small mb-4">
                                    Vui lòng nhập email bạn đã đăng ký. Hệ thống sẽ gửi {{ config('nosql.strict_srs') ? 'mã xác nhận qua email' : 'liên kết khôi phục mật khẩu' }}.
                                </p>

                                @if (session('status'))
                                    <div class="alert alert-success alert-dismissible fade show mb-4" role="alert">
                                        <i class="fas fa-check-circle me-1"></i> {{ session('status') }}
                                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                    </div>
                                @endif

                                @if ($errors->any())
                                    <div role="alert" class="alert alert-danger mb-4" style="font-size: 14px;">
                                        <ul class="mb-0 ps-3">
                                            @foreach ($errors->all() as $error)
                                                <li>{{ $error }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                <form method="POST" action="{{ route('password.email') }}" class="form-signup">
                                    @csrf

                                    <div class="form-group mb-4">
                                        <label for="email" class="form-label fw-semibold text-secondary small">Email xác thực <span class="text-danger">*</span></label>
                                        <div class="input-group">
                                            <span class="input-group-text bg-white border-end-0 text-muted">
                                                <i class="fas fa-envelope"></i>
                                            </span>
                                            <input type="email"
                                                   id="email"
                                                   name="email"
                                                   class="form-control form-control-lg border-start-0 ps-0 @error('email') is-invalid @enderror"
                                                   value="{{ old('email') }}"
                                                   placeholder="Nhập email của bạn"
                                                   required
                                                   @error('email') aria-invalid="true" aria-describedby="reset-email-error" @enderror
                                                   autofocus>
                                            @error('email') <span id="reset-email-error" class="invalid-feedback d-block">{{ $message }}</span> @enderror
                                        </div>
                                    </div>

                                    <div class="pull-xs-left mb-3">
                                        <button type="submit" class="btn btn-primary btn-style text-uppercase">
                                            {{ config('nosql.strict_srs') ? 'GỬI MÃ XÁC NHẬN' : 'GỬI LIÊN KẾT ĐẶT LẠI MẬT KHẨU' }}
                                        </button>
                                    </div>

                                    <div class="btn_boz_khac">
                                        <div class="btn_khac w-100 d-flex justify-content-between align-items-center">
                                            <a href="{{ route('login') }}" class="btn-link-style">
                                                &larr; Quay lại đăng nhập
                                            </a>
                                            <a href="{{ route('register') }}" class="btn-link-style">
                                                Đăng ký tài khoản
                                            </a>
                                        </div>
                                    </div>
                                </form>
                                @if (config('nosql.strict_srs') && session('password_otp_email'))
                                    <form method="POST" action="{{ route('password.otp') }}" class="mt-4">
                                        @csrf
                                        <input type="hidden" name="email" value="{{ session('password_otp_email') }}">
                                        <label for="reset-otp" class="form-label">Mã xác nhận 6 số</label>
                                        <input id="reset-otp" class="form-control mb-3" name="otp" @error('otp') aria-invalid="true" aria-describedby="reset-otp-error" @enderror inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" maxlength="6" required>
                                        @error('otp') <span id="reset-otp-error" class="invalid-feedback d-block">{{ $message }}</span> @enderror
                                        <label for="reset-new-password" class="form-label">Mật khẩu mới</label>
                                        <input id="reset-new-password" class="form-control mb-3" type="password" name="password" @error('password') aria-invalid="true" aria-describedby="reset-password-error" @enderror autocomplete="new-password" required>
                                        @error('password') <span id="reset-password-error" class="invalid-feedback d-block">{{ $message }}</span> @enderror
                                        <label for="reset-confirm-password" class="form-label">Nhập lại mật khẩu</label>
                                        <input id="reset-confirm-password" class="form-control mb-3" type="password" name="password_confirmation" autocomplete="new-password" required>
                                        <button type="submit" class="btn btn-primary">Đặt lại mật khẩu</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
@endsection
