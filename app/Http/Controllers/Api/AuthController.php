<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Customer;
use App\Models\RoleCustomer;
use App\Services\PesanService;
use App\Services\CustomerService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Events\PasswordReset;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|string|email|max:255|unique:users,email',
            'password' => 'required|min:8',
            'no_hp'    => 'required|string|max:20',
        ]);

        $email = strtolower(trim($request->email));
        $noHp  = $this->normalizePhone($request->no_hp);

        if ($noHp === '' || strlen($noHp) > 15) {
            return response()->json([
                'success' => false,
                'message' => 'Format nomor WhatsApp tidak valid.',
            ], 422);
        }

        if (Customer::where('no_hp', $noHp)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor WhatsApp sudah terdaftar.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $user = User::create([
                'name'     => trim($request->name),
                'email'    => $email,
                'password' => Hash::make($request->password),
                'role'     => 'customer',
            ]);

            $defaultRoleName = 'Reguler';
            $idRole = 'ROLE-CUST-' . strtoupper(Str::slug($defaultRoleName));

            $roleCustomer = RoleCustomer::firstOrCreate(
                ['id_role_customer' => $idRole],
                ['role' => $defaultRoleName]
            );

            $idCustomer = CustomerService::generateId();

            Customer::create([
                'id_customer'      => $idCustomer,
                'user_id'          => $user->id,
                'no_hp'            => $noHp,
                'id_role_customer' => $roleCustomer->id_role_customer,
            ]);

            $token = $user->createToken('auth_token')->plainTextToken;

            DB::commit();

            return response()->json([
                'success' => true,
                'data'    => [
                    'user' => $user->load('customer'),
                ],
                'token'   => $token,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function login(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        $email = strtolower(trim($request->email));

        $user = User::with('customer')
            ->where('email', $email)
            ->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Email / Password Salah',
            ], 401);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        $user->load('customer');

        return response()->json([
            'success' => true,
            'data'    => $user,
            'token'   => $token,
        ], 200);
    }

    /**
     * Normalisasi format nomor HP ke format 628xxxxxxxxx
     */
    private function normalizePhone(string $noHp): string
    {
        $clean = preg_replace('/[^0-9]/', '', $noHp);

        if (str_starts_with($clean, '0')) {
            return '62' . substr($clean, 1);
        }

        if (str_starts_with($clean, '8')) {
            return '62' . $clean;
        }

        return $clean;
    }

    /**
     * Step 1: Request OTP ke No HP via WhatsApp (BalesOtomatis)
     */
    public function requestOtp(Request $request)
    {
        $request->validate([
            'no_hp' => 'required|string|max:20',
        ]);

        $noHp = $this->normalizePhone($request->no_hp);
        if ($noHp === '' || strlen($noHp) > 15) {
            return response()->json([
                'success' => false,
                'message' => 'Format nomor WhatsApp tidak valid.',
            ], 422);
        }

        $otp = (string) random_int(100000, 999999);

        // Simpan OTP di cache selama 5 menit
        Cache::put("otp:{$noHp}", $otp, now()->addMinutes(5));

        $customer = Customer::with('user')
            ->where('no_hp', $noHp)
            ->first();

        $pesan    = "Kode OTP login/daftar Anda: *{$otp}*\n\nBerlaku selama 5 menit. Jangan bagikan kode ini kepada siapa pun.";
        $terkirim = PesanService::sendWhatsapp($noHp, $pesan);

        if (!$terkirim) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengirim kode OTP ke WhatsApp.',
            ], 500);
        }

        return response()->json([
            'success'       => true,
            'message'       => 'Kode OTP berhasil dikirim ke WhatsApp.',
            'is_registered' => (bool) $customer,
            // Hapus/komentari 'otp_debug' saat production
            'otp_debug'     => app()->isLocal() ? $otp : null,
        ], 200);
    }

    public function checkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|string|email|max:255',
        ]);

        $email  = strtolower(trim($request->email));
        $exists = User::where('email', $email)->exists();

        if ($exists) {
            return response()->json([
                'success'   => false,
                'available' => false,
                'message'   => 'Email sudah terdaftar.',
            ], 422);
        }

        return response()->json([
            'success'   => true,
            'available' => true,
            'message'   => 'Email tersedia.',
        ], 200);
    }

    /**
     * Step 2: Verifikasi OTP sekaligus Login (jika sudah ada) atau Register (jika baru)
     */
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'no_hp' => 'required|string|max:20',
            'otp'   => 'required|digits:6',
            'name'  => 'nullable|string|max:255',
            'email' => 'nullable|string|email|max:255|unique:users,email',
        ]);

        $noHp = $this->normalizePhone($request->no_hp);
        if ($noHp === '' || strlen($noHp) > 15) {
            return response()->json([
                'success' => false,
                'message' => 'Format nomor WhatsApp tidak valid.',
            ], 422);
        }

        $cachedOtp = Cache::get("otp:{$noHp}");

        if (!$cachedOtp || $cachedOtp !== (string) $request->otp) {
            return response()->json([
                'success' => false,
                'message' => 'Kode OTP tidak valid atau sudah kedaluwarsa.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $customer = Customer::with('user')
                ->where('no_hp', $noHp)
                ->first();

            // Jika nomor HP belum terdaftar -> Auto Register
            if (!$customer) {
                $userName = $request->filled('name')
                    ? trim($request->name)
                    : 'Customer ' . substr($noHp, -4);

                $userEmail = $request->filled('email')
                    ? strtolower(trim($request->email))
                    : $noHp . '@otp.local';

                $user = User::create([
                    'name'     => $userName,
                    'email'    => $userEmail,
                    'password' => Hash::make(Str::random(24)),
                    'role'     => 'customer',
                ]);

                $defaultRoleName = 'Reguler';
                $idRole = 'ROLE-CUST-' . strtoupper(Str::slug($defaultRoleName));

                $roleCustomer = RoleCustomer::firstOrCreate(
                    ['id_role_customer' => $idRole],
                    ['role' => $defaultRoleName]
                );

                $idCustomer = CustomerService::generateId();

                Customer::create([
                    'id_customer'      => $idCustomer,
                    'user_id'          => $user->id,
                    'no_hp'            => $noHp,
                    'id_role_customer' => $roleCustomer->id_role_customer,
                ]);

                $isNewUser = true;
            } else {
                $user = $customer->user;
                $isNewUser = false;
            }

            // Hapus OTP agar tidak bisa dipakai ulang
            Cache::forget("otp:{$noHp}");

            $token = $user->createToken('auth_token')->plainTextToken;

            DB::commit();

            return response()->json([
                'success'     => true,
                'message'     => $isNewUser ? 'Registrasi & login berhasil.' : 'Login berhasil.',
                'is_new_user' => $isNewUser,
                'data'        => $user->load('customer'),
                'token'       => $token,
            ], $isNewUser ? 201 : 200);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name'  => 'required|string|max:255',
            'no_hp' => 'required|string|max:20',
        ]);

        $noHp = $this->normalizePhone($request->no_hp);
        if ($noHp === '' || strlen($noHp) > 15) {
            return response()->json([
                'success' => false,
                'message' => 'Format nomor WhatsApp tidak valid.',
            ], 422);
        }

        $exists = Customer::where('no_hp', $noHp)
            ->where('user_id', '!=', $user->id)
            ->exists();

        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => 'Nomor WhatsApp sudah digunakan akun lain.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $user->update([
                'name' => trim($request->name),
            ]);

            $user->customer()->update([
                'no_hp' => $noHp,
            ]);

            DB::commit();

            $user->load('customer');

            return response()->json([
                'success' => true,
                'message' => 'Profil berhasil diperbarui',
                'data'    => $user,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'old_password' => 'required',
            'password'     => 'required|min:8|confirmed',
        ]);

        $user = $request->user();

        if (!Hash::check($request->old_password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Password lama tidak sesuai',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diperbarui',
        ]);
    }

    public function sendResetLinkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $status = Password::sendResetLink(
            ['email' => strtolower(trim($request->email))]
        );

        if ($status == Password::RESET_LINK_SENT) {
            return response()->json([
                'success' => true,
                'message' => __($status),
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => __($status),
        ], 422);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token'    => 'required',
            'email'    => 'required|email',
            'password' => 'required|min:8|confirmed',
        ]);

        $payload = [
            'email'                 => strtolower(trim($request->email)),
            'password'              => $request->password,
            'password_confirmation' => $request->password_confirmation,
            'token'                 => $request->token,
        ];

        $status = Password::reset(
            $payload,
            function ($user) use ($request) {
                $user->forceFill([
                    'password'       => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        if ($status == Password::PASSWORD_RESET) {
            return response()->json([
                'success' => true,
                'message' => __($status),
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => __($status),
        ], 422);
    }
}