<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use Illuminate\Foundation\Auth\RegistersUsers;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class RegisterController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Register Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles the registration of new users as well as their
    | validation and creation. By default this controller uses a trait to
    | provide this functionality without requiring any additional code.
    |
    */

    use RegistersUsers;

    /**
     * Where to redirect users after registration.
     *
     * @var string
     */
    protected $redirectTo = RouteServiceProvider::HOME;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest');
    }

    /**
     * Get a validator for an incoming registration request.
     *
     *
     * @return \Illuminate\Contracts\Validation\Validator
     */
    protected function validator(array $data)
    {
        $rules = [
            // Nullable because the column is: the form offers a display
            // name but does not insist on one
            'name'     => ['nullable', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];

        $messages = [];

        // The age checkbox is only asked for when an admin turned it on,
        // so the rule and the messages that name a minimum age both hang
        // off that one setting. Naming an age the form never asked about
        // would be nonsense, and reading the age into a message that may
        // not be used left the variable undefined on every other signup.
        if (filter_var(Setting::get('age_confirmation_required', false), FILTER_VALIDATE_BOOLEAN)) {
            $ageMinimum = (int) Setting::get('age_minimum', 18);

            $rules['age_confirmed'] = ['required', 'accepted'];

            $messages['age_confirmed.required'] = 'You must confirm your age to register.';
            $messages['age_confirmed.accepted'] = "You must confirm that you are at least {$ageMinimum} years old.";
        }

        return Validator::make($data, $rules, $messages);
    }

    /**
     * Create a new user instance after a valid registration.
     *
     *
     * @return User
     */
    protected function create(array $data)
    {
        $user = User::create([
            'name'     => $data['name'] ?? null,
            'username' => $data['username'],
            'email'    => $data['email'],
            'password' => Hash::make($data['password']),
        ]);

        // What any member may do is the `user` role's to carry, and it
        // only carries it for people who actually hold it
        $user->assignDefaultRole();

        return $user;
    }
}
