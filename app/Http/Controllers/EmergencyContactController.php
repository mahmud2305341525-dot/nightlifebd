<?php

namespace App\Http\Controllers;

use App\Models\EmergencyContact;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EmergencyContactController extends Controller
{
    public function index(Request $request)
    {
        return view('contacts.index', ['contacts' => $request->user()->emergencyContacts]);
    }

    public function store(Request $request)
    {
        // Normalize input: strip non-digits for BD mobile phone normalization (+8801... / 8801... / 01...)
        $rawPhone = (string) $request->input('phone', '');
        $digits = preg_replace('/\D/', '', $rawPhone);
        if (str_starts_with($digits, '8801')) {
            $normalizedPhone = substr($digits, 2);
        } else {
            $normalizedPhone = $digits;
        }

        $request->merge([
            'phone' => $normalizedPhone,
            'name' => trim((string) $request->input('name')),
            'relation' => $request->filled('relation') ? trim((string) $request->input('relation')) : null,
            'email' => $request->filled('email') ? strtolower(trim((string) $request->input('email'))) : null,
            'telegram_chat_id' => $request->filled('telegram_chat_id') ? trim((string) $request->input('telegram_chat_id')) : null,
        ]);

        $userId = $request->user()->id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'phone' => [
                'required',
                'regex:/^01[3-9]\d{8}$/',
                Rule::unique('emergency_contacts', 'phone')->where('user_id', $userId),
            ],
            'relation' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'telegram_chat_id' => ['nullable', 'regex:/^-?\d{5,20}$/'],
        ], [
            'phone.regex' => __('Enter a valid 11-digit Bangladesh mobile number (e.g. 01712345678).'),
            'phone.unique' => __('You have already registered this phone number as an emergency contact.'),
            'telegram_chat_id.regex' => __('Telegram chat ID must be a number.'),
        ]);

        try {
            $saved = DB::transaction(function () use ($userId, $data) {
                $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();

                if ($user->emergencyContacts()->count() >= 5) {
                    return false;
                }

                $user->emergencyContacts()->create(array_merge($data, [
                    'verification_status' => 'verified',
                    'verified_at' => now(),
                ]));

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors([
                'phone' => __('You have already registered this phone number as an emergency contact.'),
            ]);
        }

        if (! $saved) {
            return back()->withInput()->withErrors(['phone' => __('Maximum five emergency contacts allowed.')]);
        }

        return back()->with('status', __('Contact saved.'));
    }

    public function destroy(Request $request, EmergencyContact $contact)
    {
        abort_unless($contact->user_id === $request->user()->id, 403);
        $contact->delete();

        return back()->with('status', 'Contact removed.');
    }

    public function telegramLink(Request $request, EmergencyContact $contact)
    {
        abort_unless($contact->user_id === $request->user()->id, 403);

        $contact->update([
            'telegram_verification_token' => Str::random(48),
            'verification_status' => 'unverified',
            'telegram_chat_id' => null,
            'verified_at' => null,
        ]);

        return back()->with('status', __('Telegram verification link generated.'));
    }

    public function telegramWebhook(Request $request)
    {
        $secret = (string) config('services.telegram.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            abort(403);
        }

        $text = (string) data_get($request->all(), 'message.text', '');
        if (! preg_match('/^\/start(?:@\S+)?\s+(\S+)$/', trim($text), $matches)) {
            return response()->json(['ok' => true]);
        }

        $chatId = data_get($request->all(), 'message.chat.id');
        if (! is_scalar($chatId) || ! preg_match('/^-?\d{5,20}$/', (string) $chatId)) {
            return response()->json(['ok' => true]);
        }

        $contact = EmergencyContact::where('telegram_verification_token', $matches[1])->first();
        if (! $contact) {
            return response()->json(['ok' => true]);
        }

        $contact->update([
            'telegram_chat_id' => (string) $chatId,
            'verification_status' => 'verified',
            'verified_at' => now(),
            'telegram_verification_token' => null,
        ]);

        return response()->json(['ok' => true]);
    }
}
