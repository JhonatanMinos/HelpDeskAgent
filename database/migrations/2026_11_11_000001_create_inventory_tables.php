<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // Vínculo opcional con una cuenta de la app: un empleado puede no
            // tener acceso al helpdesk, y dos empleados no pueden reclamar la
            // misma cuenta.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('job_title')->nullable();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'name']);
        });

        Schema::create('computer_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->enum('type', ['laptop', 'desktop', 'server', 'monitor', 'printer', 'other'])->default('other');
            $table->enum('status', ['available', 'assigned', 'maintenance', 'retired'])->default('available');
            $table->string('brand')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('purchased_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'status']);
            $table->index(['team_id', 'type']);
        });

        Schema::create('email_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            // Un buzón compartido no pertenece a nadie, así que la relación es
            // opcional incluso para cuentas corporativas o alias.
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('address');
            $table->enum('type', ['corporate', 'alias', 'shared'])->default('corporate');
            $table->enum('status', ['active', 'suspended', 'retired'])->default('active');
            $table->text('notes')->nullable();
            $table->timestamps();

            // Una dirección no se puede repetir dentro del mismo equipo, pero
            // dos equipos distintos sí pueden tener cada uno su propia cuenta.
            $table->unique(['team_id', 'address']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_accounts');
        Schema::dropIfExists('computer_assets');
        Schema::dropIfExists('employees');
    }
};
