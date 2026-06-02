<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Admin user
        User::create([
            'name' => 'Admin User',
            'email' => 'admin@pos.com',
            'password' => 'admin123',
            'phone' => '1234567890',
            'city' => 'New York',
            'role' => 'admin',
            'status' => 'active',
        ]);

        // Manager user
        User::create([
            'name' => 'Store Manager',
            'email' => 'manager@pos.com',
            'password' => 'manager123',
            'phone' => '0987654321',
            'city' => 'Los Angeles',
            'role' => 'manager',
            'status' => 'active',
        ]);

        // Regular user
        User::create([
            'name' => 'Sales Staff',
            'email' => 'user@pos.com',
            'password' => 'user123',
            'phone' => '5555555555',
            'city' => 'Chicago',
            'role' => 'user',
            'status' => 'active',
        ]);

        // Inactive user
        User::create([
            'name' => 'Inactive User',
            'email' => 'inactive@pos.com',
            'password' => 'password123',
            'phone' => '4444444444',
            'city' => 'Houston',
            'role' => 'user',
            'status' => 'inactive',
        ]);

        // Additional test users
        User::factory(5)->create();
    }
}
