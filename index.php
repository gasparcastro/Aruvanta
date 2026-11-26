<?php
session_start();

// Si el usuario ya inició sesión, lo mandamos al juego
if (isset($_SESSION['usuario'])) {
    header("Location: juego.php");
    exit();
}

// Procesar la creación del personaje
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['nombre'])) {
    $nombre = htmlspecialchars($_POST['nombre']);
    if (!empty($nombre)) {
        $_SESSION['usuario'] = $nombre;
        // Generamos una semilla basada en el nombre para que el mundo sea persistente
        $_SESSION['semilla'] = crc32($nombre); 
        header("Location: juego.php");
        exit();
    }
}
?>

<style>
    body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #2c3e50; color: white; display: flex; justify-content: center; align-items: center; height: 100vh; margin: 0; }
    .login-box { background: #34495e; padding: 40px; border-radius: 15px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); text-align: center; }
    input { padding: 10px; border-radius: 5px; border: none; margin-bottom: 20px; width: 200px; }
    button { padding: 10px 20px; background: #27ae60; color: white; border: none; border-radius: 5px; cursor: pointer; font-weight: bold; }
    button:hover { background: #2ecc71; }
</style>

<div class="login-box">
    <h1>🏝️ Supervivencia</h1>
    <p>Ingresa el nombre de tu superviviente:</p>
    <form method="POST">
        <input type="text" name="nombre" placeholder="Tu nombre..." required><br>
        <button type="submit">Iniciar Aventura</button>
    </form>
</div>
