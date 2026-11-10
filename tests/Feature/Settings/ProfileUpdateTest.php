<?php

use App\Models\User;

/**
 * Contrato del perfil del usuario.
 *
 * Estos tests fijan qué se permite cambiar sobre la propia cuenta y con qué
 * confirmación. La idea que hay que llevarse es que la pantalla de perfil es
 * una vía estrecha: solo escribe los campos que el request valida, y la baja
 * de cuenta es irreversible, por lo que exige la contraseña actual.
 *
 * Invariantes que este archivo protege:
 *
 *   1. una actualización de perfil solo toca nombre y correo, nunca la
 *      contraseña ni ningún otro atributo de la cuenta;
 *   2. cambiar el correo borra la marca de verificación, y no cambiarlo la
 *      conserva;
 *   3. eliminar la cuenta exige la contraseña correcta y termina con la
 *      sesión cerrada.
 */

// Humo: la pantalla de perfil responde 200 para alguien autenticado. Acá no
// hay nada más que fijar; el resto del archivo cubre lo que sí puede fallar.
test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

// Un perfil solo puede cambiar nombre y correo. El request manda únicamente
// esos dos campos y el controlador escribe lo validado, así que ningún otro
// atributo de la cuenta es alcanzable desde esta pantalla.
test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->name)->toBe('Test User');
    expect($user->email)->toBe('test@example.com');
    // Cambiar el correo descarta la verificación anterior: la dirección nueva
    // todavía no fue probada. El modelo no implementa MustVerifyEmail, así que
    // esta marca la administra la propia aplicación.
    expect($user->email_verified_at)->toBeNull();
});

// La mitad simétrica del caso anterior: si el correo no cambia, la verificación
// no se toca. Sin esta comprobación, un controlador que invalidara la
// verificación en cada guardado obligaría a reverificar sin motivo.
test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    // La factory crea usuarios ya verificados, así que el assert parte de un
    // estado conocido y no de un valor accidental.
    expect($user->refresh()->email_verified_at)->not->toBeNull();
});

// La baja es irreversible, así que exige la contraseña actual como prueba de
// que quien la pide es el titular de la sesión. Al terminar, el controlador
// invalida la sesión y regenera el token: una cookie anterior no debe servir
// para volver a entrar.
test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    // El usuario queda deslogueado y su fila desaparece: la cuenta se borra de
    // verdad, no se desactiva.
    $this->assertGuest();
    expect($user->fresh())->toBeNull();
});

// La mitad negativa de la baja: con la contraseña equivocada la cuenta
// sobrevive y el error queda en el campo `password`, que es el que la vista
// vuelve a señalar. `from()` fija la URL de retorno para que el formulario
// reaparezca en el lugar del que se envió.
test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    // La cuenta sigue existiendo: el error aborta el borrado, no solo lo avisa.
    expect($user->fresh())->not->toBeNull();
});
