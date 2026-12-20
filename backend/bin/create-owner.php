<?php
declare(strict_types=1);

use Kidonest\Auth\ConsoleInput;
use Kidonest\Auth\OwnerAlreadyExistsException;
use Kidonest\Auth\OwnerBootstrapper;
use Kidonest\Database\ConnectionFactory;
use Kidonest\Http\ExceptionHandler;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . DIRECTORY_SEPARATOR
    . 'config' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$password = '';
$confirmation = '';

try {
    $connection = ConnectionFactory::create();
    $bootstrapper = new OwnerBootstrapper();
    if ($bootstrapper->ownerExists($connection)) {
        fwrite(STDERR, "An Owner account already exists; no account was created.\n");
        exit(1);
    }

    $name = ConsoleInput::readLine('Owner name');
    $email = ConsoleInput::readLine('Owner email');
    $password = ConsoleInput::readHidden('Owner password');
    $confirmation = ConsoleInput::readHidden('Confirm password');

    if (!hash_equals($password, $confirmation)) {
        throw new RuntimeException('The password entries do not match.');
    }

    $bootstrapper->createFirstOwner($connection, $name, $email, $password);
    fwrite(STDOUT, "Initial Owner account created.\n");
} catch (OwnerAlreadyExistsException $exception) {
    fwrite(STDERR, "An Owner account already exists; no account was created.\n");
    exit(1);
} catch (Throwable $exception) {
    ExceptionHandler::logThrowable($exception);
    fwrite(STDERR, "Owner bootstrap failed. Check the PHP/server error log.\n");
    exit(1);
} finally {
    ConsoleInput::clear($password);
    ConsoleInput::clear($confirmation);
}
