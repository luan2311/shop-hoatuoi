<?php

namespace App\Http\Controllers;

use App\Http\Requests\ContactRequest;
use App\Models\Contact;
use App\Services\NoSql\AuditTrail;
use App\Services\NoSql\SecureState;

class ContactController extends Controller
{
    public function index()
    {
        return view('contact');
    }

    public function store(ContactRequest $request)
    {
        // Ô "name" trên form lưu vào field full_name; code (CT001...) và status do model tự gán
        app(SecureState::class)->limit('contact', (string) $request->ip(), 5, 3600);
        $contact = Contact::create([
            'full_name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'phone' => $request->validated('phone'),
            'message' => $request->validated('message'),
        ]);
        app(AuditTrail::class)->record('CONTACT_CREATED', $request->user(), (string) $contact->getKey());

        return redirect('/contact')
            ->with('success', 'Gửi liên hệ thành công! Cửa hàng sẽ liên hệ lại sớm nhất.');
    }
}
