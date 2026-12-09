<?php

namespace App\Services;

use App\Contracts\BackupServiceInterface;
use Aws\S3\Exception\S3Exception;
use Carbon\Carbon;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * BackupService
 *
 * Servicio centralizado para operaciones de backup.
 * Maneja creación, restauración, listado y retención de backups.
 *
 * @phpstan-type BackupInfo array{filename: string, path: string, location: string, size: int|false, size_mb: float, type: string, compressed: bool, created_at: string, created_at_human: string}
 */
class BackupService implements BackupServiceInterface
{
    /**
     * Crear backup de base de datos
     *
     * @param  bool  $compress  Comprimir el backup
     * @param  bool  $uploadToRemote  Subir a almacenamiento remoto
     * @return array<string, mixed> Información del backup creado
     */
    public function createDatabaseBackup(bool $compress = true, bool $uploadToRemote = true): array
    {
        /** @var array{local_path: string, remote: array{enabled: bool, disk: string, path: string}, compression: array{enabled: bool}, database: array{connection: string}} $config */
        $config = config('backups');
        /** @var array{database: string, username: string, password: string, host: string, port?: int|string} $connection */
        $connection = config("database.connections.{$config['database']['connection']}");

        $database = $connection['database'];
        $username = $connection['username'];
        $password = $connection['password'];
        $host = $connection['host'];
        $port = (string) ($connection['port'] ?? 5432);

        $timestamp = now()->format('Y-m-d_H-i-s');
        $filename = "backup_db_{$database}_{$timestamp}.sql";
        $localPath = $config['local_path'];
        $backupPath = "{$localPath}/{$filename}";

        // Crear directorio si no existe
        if (! is_dir($localPath)) {
            mkdir($localPath, 0755, true);
        }

        // Comando pg_dump
        $command = sprintf(
            'PGPASSWORD=%s pg_dump -h %s -p %s -U %s -d %s -F c -f %s',
            escapeshellarg($password),
            escapeshellarg($host),
            escapeshellarg($port),
            escapeshellarg($username),
            escapeshellarg($database),
            escapeshellarg($backupPath)
        );

        exec($command, $output, $returnCode);

        if ($returnCode !== 0) {
            throw new \RuntimeException('Error al ejecutar pg_dump: '.implode("\n", $output));
        }

        $finalPath = $backupPath;
        $finalFilename = $filename;

        // Comprimir si está habilitado
        if ($compress && $config['compression']['enabled']) {
            $compressedPath = $backupPath.'.gz';
            exec("gzip -c {$backupPath} > {$compressedPath}", $compressOutput, $compressReturnCode);

            if ($compressReturnCode === 0) {
                unlink($backupPath);
                $finalPath = $compressedPath;
                $finalFilename = $filename.'.gz';
            } else {
                Log::warning('Error al comprimir backup, manteniendo sin comprimir', [
                    'error' => implode("\n", $compressOutput),
                ]);
            }
        }

        $fileSize = filesize($finalPath);
        $fileSizeMB = round($fileSize / 1024 / 1024, 2);

        $backupInfo = [
            'filename' => $finalFilename,
            'path' => $finalPath,
            'size' => $fileSize,
            'size_mb' => $fileSizeMB,
            'type' => 'database',
            'created_at' => now()->toIso8601String(),
            'compressed' => $compress && $config['compression']['enabled'],
            'remote_uploaded' => false,
        ];

        // Intentar subir a almacenamiento remoto (S3/MinIO)
        // Si falla, el backup se mantiene en storage local
        if ($uploadToRemote && $config['remote']['enabled']) {
            try {
                $remotePath = $this->uploadToRemote($finalPath, $finalFilename);
                $backupInfo['remote_path'] = $remotePath;
                $backupInfo['remote_uploaded'] = true;
                Log::info('Backup subido exitosamente a almacenamiento remoto', [
                    'backup' => $finalFilename,
                    'remote_path' => $remotePath,
                ]);
            } catch (\Exception $e) {
                // No fallar el backup completo si falla la subida remota
                // El backup queda en storage local como respaldo
                Log::warning('No se pudo subir backup a almacenamiento remoto, manteniendo en storage local', [
                    'error' => $e->getMessage(),
                    'backup' => $finalFilename,
                    'local_path' => $finalPath,
                ]);
                $backupInfo['remote_upload_error'] = $e->getMessage();
            }
        } else {
            // Si remoto no está habilitado, solo mantener en local
            Log::info('Backup guardado en storage local (remoto deshabilitado)', [
                'backup' => $finalFilename,
                'local_path' => $finalPath,
            ]);
        }

        Log::info('Backup de base de datos creado', $backupInfo);

        return $backupInfo;
    }

    /**
     * Subir backup a almacenamiento remoto (S3/MinIO)
     *
     * @param  string  $localPath  Ruta local del archivo
     * @param  string  $filename  Nombre del archivo
     * @return string Ruta remota del archivo
     *
     * @throws \Exception Si falla la subida
     */
    public function uploadToRemote(string $localPath, string $filename): string
    {
        /** @var array{local_path: string, remote: array{enabled: bool, disk: string, path: string}, compression: array{enabled: bool}, database: array{connection: string}} $config */
        $config = config('backups');
        $remotePath = rtrim($config['remote']['path'], '/').'/'.$filename;
        $diskName = $config['remote']['disk'];

        // Verificar que el disco esté configurado
        /** @var array{driver?: string, bucket?: string}|null $diskConfig */
        $diskConfig = config("filesystems.disks.{$diskName}");
        if (! $diskConfig) {
            throw new \RuntimeException("Disco de almacenamiento remoto '{$diskName}' no está configurado");
        }

        try {
            $disk = Storage::disk($diskName);

            // Verificar que el archivo local existe
            if (! file_exists($localPath)) {
                throw new \RuntimeException("Archivo local no encontrado: {$localPath}");
            }

            // Leer contenido del archivo
            $content = file_get_contents($localPath);
            if ($content === false) {
                throw new \RuntimeException("No se pudo leer el archivo local: {$localPath}");
            }

            // Para S3, verificar que el bucket exista
            // Nota: No podemos crear buckets automáticamente desde Laravel Storage
            // El bucket debe existir previamente en MinIO/S3
            if ($diskName === 's3' && isset($diskConfig['bucket'])) {
                try {
                    // Intentar verificar acceso al bucket listando archivos
                    $disk->files($config['remote']['path']);
                } catch (S3Exception $e) {
                    if ($e->getAwsErrorCode() === 'NoSuchBucket') {
                        throw new \RuntimeException(
                            "El bucket '{$diskConfig['bucket']}' no existe en S3/MinIO. ".
                            'Crea el bucket primero usando la consola de MinIO o AWS S3.'
                        );
                    }
                    // Otros errores: continuar e intentar subir de todas formas
                    Log::warning('No se pudo verificar acceso al bucket S3, intentando subir de todas formas', [
                        'bucket' => $diskConfig['bucket'],
                        'error' => $e->getMessage(),
                    ]);
                } catch (\Exception $e) {
                    // Otros errores: continuar e intentar subir de todas formas
                    Log::warning('No se pudo verificar acceso al bucket S3, intentando subir de todas formas', [
                        'bucket' => $diskConfig['bucket'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Subir a S3/MinIO
            try {
                $uploaded = $disk->put($remotePath, $content);
            } catch (S3Exception $e) {
                // Error específico de AWS S3
                $awsMessage = $e->getAwsErrorMessage() ?? $e->getMessage();
                $awsCode = $e->getAwsErrorCode() ?? 'Unknown';

                throw new \RuntimeException("Error AWS S3 [{$awsCode}]: {$awsMessage}", 0, $e);
            } catch (\Exception $e) {
                // Otros errores
                throw new \RuntimeException("Error al subir archivo: {$e->getMessage()}", 0, $e);
            }

            if (! $uploaded) {
                throw new \RuntimeException("Error al subir archivo a {$diskName}. Verificar credenciales y acceso al bucket.");
            }

            return $remotePath;
        } catch (S3Exception $e) {
            // Error específico de AWS S3
            $message = $e->getAwsErrorMessage() ?? $e->getMessage();

            throw new \RuntimeException("Error AWS S3: {$message}", 0, $e);
        } catch (\Exception $e) {
            // Re-lanzar con contexto adicional
            throw new \RuntimeException("Error al subir backup a {$diskName}: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Listar backups disponibles
     *
     * @param  string|null  $type  Tipo de backup ('database', 'files', null para todos)
     * @param  bool  $includeRemote  Incluir backups remotos
     * @return list<BackupInfo> Lista de backups
     */
    public function listBackups(?string $type = null, bool $includeRemote = false): array
    {
        /** @var array{local_path: string, remote: array{enabled: bool, disk: string, path: string}, compression: array{enabled: bool}, database: array{connection: string}} $config */
        $config = config('backups');
        /** @var list<BackupInfo> $backups */
        $backups = [];

        // Backups locales
        $localPath = $config['local_path'];
        if (is_dir($localPath)) {
            $files = glob("{$localPath}/backup_*.{sql,sql.gz}", GLOB_BRACE) ?: [];

            foreach ($files as $file) {
                $filename = basename($file);
                $backupInfo = $this->getBackupInfo($file, $filename, 'local');

                if ($type === null || $backupInfo['type'] === $type) {
                    $backups[] = $backupInfo;
                }
            }
        }

        // Backups remotos
        if ($includeRemote && $config['remote']['enabled']) {
            try {
                $disk = Storage::disk($config['remote']['disk']);
                $remotePath = $config['remote']['path'];
                $remoteFiles = $disk->files($remotePath);

                foreach ($remoteFiles as $remoteFile) {
                    $filename = basename($remoteFile);
                    if (preg_match('/^backup_.*\.(sql|sql\.gz)$/', $filename)) {
                        $backupInfo = $this->getBackupInfoFromRemote($disk, $remoteFile, $filename);

                        if ($type === null || $backupInfo['type'] === $type) {
                            $backups[] = $backupInfo;
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('Error al listar backups remotos', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Ordenar por fecha (más reciente primero)
        usort($backups, function ($a, $b) {
            return strtotime($b['created_at']) - strtotime($a['created_at']);
        });

        return $backups;
    }

    /**
     * Obtener información de un backup local
     *
     * @return BackupInfo
     */
    protected function getBackupInfo(string $filePath, string $filename, string $location): array
    {
        $fileSize = filesize($filePath);
        $fileSizeMB = round($fileSize / 1024 / 1024, 2);
        $createdAt = Carbon::createFromTimestamp((int) filemtime($filePath));

        // Extraer tipo y fecha del nombre del archivo
        $type = 'database'; // Por ahora solo database
        $compressed = str_ends_with($filename, '.gz');

        return [
            'filename' => $filename,
            'path' => $filePath,
            'location' => $location,
            'size' => $fileSize,
            'size_mb' => $fileSizeMB,
            'type' => $type,
            'compressed' => $compressed,
            'created_at' => $createdAt->toIso8601String(),
            'created_at_human' => $createdAt->diffForHumans(),
        ];
    }

    /**
     * Obtener información de un backup remoto
     *
     * @param  Filesystem  $disk
     * @return BackupInfo
     */
    protected function getBackupInfoFromRemote($disk, string $remotePath, string $filename): array
    {
        $fileSize = $disk->size($remotePath);
        $fileSizeMB = round($fileSize / 1024 / 1024, 2);
        $lastModified = $disk->lastModified($remotePath);
        $createdAt = Carbon::createFromTimestamp($lastModified);

        $type = 'database';
        $compressed = str_ends_with($filename, '.gz');

        return [
            'filename' => $filename,
            'path' => $remotePath,
            'location' => 'remote',
            'size' => $fileSize,
            'size_mb' => $fileSizeMB,
            'type' => $type,
            'compressed' => $compressed,
            'created_at' => $createdAt->toIso8601String(),
            'created_at_human' => $createdAt->diffForHumans(),
        ];
    }

    /**
     * Restaurar backup de base de datos
     *
     * @param  string  $backupPath  Ruta del backup a restaurar
     * @param  bool  $confirm  Confirmación requerida
     * @return bool True si se restauró exitosamente
     */
    public function restoreDatabaseBackup(string $backupPath, bool $confirm = true): bool
    {
        /** @var array{local_path: string, remote: array{enabled: bool, disk: string, path: string}, compression: array{enabled: bool}, database: array{connection: string}} $config */
        $config = config('backups');

        // Un archivo local se restaura sin tocar el disco remoto: si S3 no responde, no debe impedir una restauración local.
        $isRemote = ! file_exists($backupPath);
        if ($isRemote && ! Storage::disk($config['remote']['disk'])->exists($backupPath)) {
            throw new \RuntimeException("Backup no encontrado: {$backupPath}");
        }

        /** @var array{database: string, username: string, password: string, host: string, port?: int|string} $connection */
        $connection = config("database.connections.{$config['database']['connection']}");

        $database = $connection['database'];
        $username = $connection['username'];
        $password = $connection['password'];
        $host = $connection['host'];
        $port = (string) ($connection['port'] ?? 5432);

        // Si es remoto, descargarlo temporalmente
        $tempPath = null;

        if ($isRemote) {
            $tempPath = storage_path('app/temp/'.basename($backupPath));
            $tempDir = dirname($tempPath);
            if (! is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }
            $disk = Storage::disk($config['remote']['disk']);
            file_put_contents($tempPath, $disk->get($backupPath));
            $backupPath = $tempPath;
        }

        // Descomprimir si es necesario
        $isCompressed = str_ends_with($backupPath, '.gz');
        $finalPath = $backupPath;
        $tempUncompressedPath = null;

        if ($isCompressed) {
            // Crear ruta temporal para archivo descomprimido
            $tempUncompressedPath = sys_get_temp_dir().'/'.uniqid('backup_restore_', true).'.sql';
            exec('gunzip -c '.escapeshellarg($backupPath).' > '.escapeshellarg($tempUncompressedPath).' 2>&1', $output, $returnCode);

            if ($returnCode !== 0) {
                throw new \RuntimeException('Error al descomprimir backup: '.implode("\n", $output));
            }

            $finalPath = $tempUncompressedPath;
        }

        try {
            // Determinar si es formato custom (-F c) o SQL plano
            // Los backups en formato custom empiezan con "PGDMP" (magic bytes)
            $isCustomFormat = false;

            if (file_exists($finalPath)) {
                $handle = fopen($finalPath, 'rb');
                if ($handle) {
                    $header = fread($handle, 5);
                    fclose($handle);

                    if ($header === 'PGDMP') {
                        $isCustomFormat = true;
                    } else {
                        $handle = fopen($finalPath, 'rb');
                        $firstLine = $handle ? (string) fgets($handle, 100) : '';
                        if ($handle) {
                            fclose($handle);
                        }

                        $isCustomFormat = ! (
                            str_starts_with(trim($firstLine), '--') ||
                            str_starts_with(trim($firstLine), 'CREATE') ||
                            str_starts_with(trim($firstLine), 'SET') ||
                            str_starts_with(trim($firstLine), 'BEGIN')
                        );
                    }
                }
            }

            if ($isCustomFormat) {
                $command = sprintf(
                    'PGPASSWORD=%s pg_restore -h %s -p %s -U %s -d %s --clean --if-exists --no-owner --no-acl %s 2>&1',
                    escapeshellarg($password),
                    escapeshellarg($host),
                    escapeshellarg($port),
                    escapeshellarg($username),
                    escapeshellarg($database),
                    escapeshellarg($finalPath)
                );
            } else {
                $command = sprintf(
                    'PGPASSWORD=%s psql -h %s -p %s -U %s -d %s -f %s 2>&1',
                    escapeshellarg($password),
                    escapeshellarg($host),
                    escapeshellarg($port),
                    escapeshellarg($username),
                    escapeshellarg($database),
                    escapeshellarg($finalPath)
                );
            }

            exec($command, $output, $returnCode);

            if ($returnCode !== 0) {
                throw new \RuntimeException('Error al restaurar backup: '.implode("\n", $output));
            }

            Log::info('Backup restaurado exitosamente', [
                'backup' => basename($backupPath),
                'format' => $isCustomFormat ? 'custom' : 'sql',
            ]);

            return true;
        } finally {
            // Limpiar archivos temporales
            if ($tempUncompressedPath && file_exists($tempUncompressedPath)) {
                unlink($tempUncompressedPath);
            }
            if ($tempPath && file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * Limpiar backups antiguos según política de retención
     *
     * @return array<string, mixed> Estadísticas de limpieza
     */
    public function cleanOldBackups(): array
    {
        /** @var array{local_path: string, remote: array{enabled: bool, disk: string, path: string}, compression: array{enabled: bool}, database: array{connection: string}} $config */
        $config = config('backups');
        $stats = [
            'deleted_local' => 0,
            'deleted_remote' => 0,
            'kept_daily' => 0,
            'kept_weekly' => 0,
            'kept_monthly' => 0,
        ];

        $backups = $this->listBackups(null, true);
        $now = now();

        $dailyBackups = [];
        $weeklyBackups = [];
        $monthlyBackups = [];

        foreach ($backups as $backup) {
            $createdAt = Carbon::parse($backup['created_at']);
            $daysOld = $now->diffInDays($createdAt);

            if ($daysOld <= 7) {
                $dailyBackups[] = $backup;
            } elseif ($daysOld <= 30) {
                $weekKey = $createdAt->format('Y-W');
                if (! isset($weeklyBackups[$weekKey])) {
                    $weeklyBackups[$weekKey] = $backup;
                } else {
                    if ($createdAt->gt(Carbon::parse($weeklyBackups[$weekKey]['created_at']))) {
                        $weeklyBackups[$weekKey] = $backup;
                    }
                }
            } else {
                $monthKey = $createdAt->format('Y-m');
                if (! isset($monthlyBackups[$monthKey])) {
                    $monthlyBackups[$monthKey] = $backup;
                } else {
                    if ($createdAt->gt(Carbon::parse($monthlyBackups[$monthKey]['created_at']))) {
                        $monthlyBackups[$monthKey] = $backup;
                    }
                }
            }
        }

        $backupsToKeep = array_merge(
            $dailyBackups,
            array_values($weeklyBackups),
            array_values($monthlyBackups)
        );
        $backupsToKeepFilenames = array_column($backupsToKeep, 'filename');

        foreach ($backups as $backup) {
            if (! in_array($backup['filename'], $backupsToKeepFilenames)) {
                try {
                    if ($backup['location'] === 'local') {
                        if (file_exists($backup['path'])) {
                            unlink($backup['path']);
                            $stats['deleted_local']++;
                        }
                    } elseif ($backup['location'] === 'remote' && $config['remote']['enabled']) {
                        $disk = Storage::disk($config['remote']['disk']);
                        if ($disk->exists($backup['path'])) {
                            $disk->delete($backup['path']);
                            $stats['deleted_remote']++;
                        }
                    }
                } catch (\Exception $e) {
                    Log::warning('Error al eliminar backup antiguo', [
                        'backup' => $backup['filename'],
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                $createdAt = Carbon::parse($backup['created_at']);
                $daysOld = $now->diffInDays($createdAt);

                if ($daysOld <= 7) {
                    $stats['kept_daily']++;
                } elseif ($daysOld <= 30) {
                    $stats['kept_weekly']++;
                } else {
                    $stats['kept_monthly']++;
                }
            }
        }

        Log::info('Limpieza de backups antiguos completada', $stats);

        return $stats;
    }
}
