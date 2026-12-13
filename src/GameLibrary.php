<?php
declare(strict_types=1);

final class GameLibrary
{
    // Folder names and cores are explicit because several systems use the same file extensions.
    private const SYSTEMS = [
        'nes' => ['NES / Famicom', 'nes', ['nes', 'fds', 'unf', 'unif']],
        'snes' => ['Super Nintendo', 'snes', ['sfc', 'smc']],
        'gb' => ['Game Boy / Game Boy Color', 'gb', ['gb', 'gbc']],
        'gba' => ['Game Boy Advance', 'gba', ['gba']],
        'n64' => ['Nintendo 64', 'n64', ['z64', 'n64', 'v64']],
        'nds' => ['Nintendo DS', 'nds', ['nds']],
        'megadrive' => ['Mega Drive / Genesis', 'segaMD', ['md', 'gen', 'smd', 'bin']],
        'mastersystem' => ['Master System', 'segaMS', ['sms']],
        'gamegear' => ['Game Gear', 'segaGG', ['gg']],
        'atari2600' => ['Atari 2600', 'atari2600', ['a26', 'bin']],
        'atari5200' => ['Atari 5200', 'atari5200', ['a52', 'bin']],
        'atari7800' => ['Atari 7800', 'atari7800', ['a78', 'bin']],
        'jaguar' => ['Atari Jaguar', 'jaguar', ['j64', 'jag', 'rom', 'abs', 'cof']],
        'lynx' => ['Atari Lynx', 'lynx', ['lnx']],
        'arcade' => ['Arcade / FinalBurn Neo', 'arcade', []],
        'mame' => ['Arcade / MAME', 'mame', []],
        'coleco' => ['ColecoVision', 'coleco', ['col', 'cv', 'bin', 'rom']],
        'virtualboy' => ['Virtual Boy', 'vb', ['vb', 'vboy', 'bin']],
        'segacd' => ['Sega CD', 'segaCD', ['chd', 'iso']],
        'sega32x' => ['Sega 32X', 'sega32x', ['32x', 'bin', 'md']],
        'saturn' => ['Sega Saturn', 'segaSaturn', ['chd', 'iso']],
        'ngp' => ['Neo Geo Pocket / Color', 'ngp', ['ngp', 'ngc']],
        'pce' => ['PC Engine / TurboGrafx-16', 'pce', ['pce', 'chd']],
        'pcfx' => ['PC-FX', 'pcfx', ['chd']],
        'psx' => ['PlayStation', 'psx', ['chd', 'pbp', 'img']],
        'psp' => ['PlayStation Portable', 'psp', ['iso', 'cso', 'pbp', 'elf', 'prx']],
        '3do' => ['3DO', '3do', ['chd', 'iso']],
        'wonderswan' => ['WonderSwan / Color', 'ws', ['ws', 'wsc', 'pc2']],
        'amiga' => ['Commodore Amiga', 'amiga', ['adf', 'adz', 'hdf', 'ipf', 'lha', 'slave', 'chd']],
        'c64' => ['Commodore 64', 'c64', ['d64', 'd71', 'd81', 'g64', 't64', 'tap', 'crt', 'prg', 'p00']],
        'c128' => ['Commodore 128', 'c128', ['d64', 'd71', 'd81', 'g64', 't64', 'tap', 'crt', 'prg', 'p00']],
        'pet' => ['Commodore PET', 'pet', ['d64', 'd80', 'd82', 'tap', 'prg', 'p00']],
        'plus4' => ['Commodore Plus/4', 'plus4', ['d64', 'd81', 'tap', 'prg', 'p00', 'crt', 'bin']],
        'vic20' => ['Commodore VIC-20', 'vic20', ['d64', 'd81', 'tap', 'prg', 'p00', 'crt', 'bin']],
        'dos' => ['MS-DOS', 'dos', ['conf']],
        'cdi' => ['Philips CD-i', 'same_cdi', ['chd', 'iso']],
        'doom' => ['Doom / PrBoom', 'prboom', ['wad', 'iwad', 'pwad']],
        'cpc' => ['Amstrad CPC', 'cap32', ['dsk', 'cdt', 'sna', 'voc', 'cpr']],
        'zx81' => ['Sinclair ZX81', '81', ['p', 'tzx', 't81']],
        'zxspectrum' => ['ZX Spectrum', 'fuse', ['tap', 'tzx', 'z80', 'rzx', 'scl', 'trd']],
    ];

    private static function accepts(array $system, string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), [...$system[2], 'zip', '7z'], true);
    }

    public static function catalog(FileManager $files, int $user, string $root): array
    {
        if ($root === '') return [];
        try {
            $base = AppLibraryFolders::directory($files, $user, $root);
            $folders = $files->listDir($root, $user)['items'];
        } catch (FileManagerException $error) {
            if (!in_array($error->getCode(), [403, 404], true)) throw $error;
            return [];
        }

        $catalog = [];
        foreach ($folders as $folder) {
            $id = strtolower($folder['name']);
            $system = self::SYSTEMS[$id] ?? null;
            if (!$folder['isDir'] || !$folder['readable'] || $system === null) continue;
            $directory = rtrim($base, '/\\') . '/' . $folder['name'];
            if (!self::directPath($directory)) continue;
            $games = [];
            foreach ($files->listDir($folder['vpath'], $user)['items'] as $item) {
                if ($item['isDir'] || !$item['readable'] || !self::accepts($system, $item['name'])) continue;
                $name = $item['name'];
                if (!self::directPath($directory . '/' . $name)) continue;
                $games[] = [
                    'file' => $name, 'title' => pathinfo($name, PATHINFO_FILENAME), 'size' => $item['size'],
                    'core' => $id === 'psx' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'chd'
                        ? 'mednafen_psx_hw' : $system[1],
                    'id' => (int) hexdec(substr(hash('sha256', $user . ':' . $item['vpath']), 0, 8)),
                    'hasCover' => is_file(self::coverPath($directory . '/' . $name)),
                ];
            }
            if ($games !== []) {
                $catalog[] = ['folder' => $folder['name'], 'label' => $system[0], 'core' => $system[1],
                    'firmware' => self::firmware($directory), 'games' => $games];
            }
        }
        return $catalog;
    }

    private static function directPath(string $path): bool
    {
        $resolved = realpath($path);
        return $resolved !== false && AppLibraryFolders::comparable($resolved) === AppLibraryFolders::comparable($path);
    }

    private static function firmware(string $directory): ?string
    {
        $folder = $directory . '/bios';
        if (!is_dir($folder) || !is_readable($folder) || !self::directPath($folder)) return null;
        $firmware = null;
        foreach (new FilesystemIterator($folder, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (!$entry->isFile() || !$entry->isReadable() || !self::directPath($entry->getPathname()) ||
                !in_array(strtolower($entry->getExtension()), ['bin','rom','zip','bios','a52','col'], true)) continue;
            if ($firmware !== null) return null;
            $firmware = $entry->getFilename();
        }
        return $firmware;
    }

    private static function coverPath(string $rom): string
    {
        return str_replace(chr(92), '/', dirname($rom)) . '/covers/' . pathinfo($rom, PATHINFO_FILENAME) . '.png';
    }

    public static function cover(string $rom): string
    {
        $path = self::coverPath($rom);
        $size = self::directPath($path) && is_file($path) && is_readable($path) ? @filesize($path) : false;
        $image = $size && $size <= 4 * 1024 * 1024 ? @getimagesize($path) : false;
        if ($image === false || $image[2] !== IMAGETYPE_PNG || $image[0] > 4096 || $image[1] > 4096) {
            throw new FileManagerException('Capa indisponível.', 404);
        }
        return $path;
    }

    public static function rom(FileManager $files, int $user, string $root, mixed $folder, mixed $name, bool $bios = false): string
    {
        $system = is_string($folder) ? self::SYSTEMS[strtolower($folder)] ?? null : null;
        if ($root === '' || $system === null || !is_string($name) || strlen($name) > 255 ||
            str_contains($name, '/') || str_contains($name, chr(92)) || preg_match('/[[:cntrl:]]/', $name) ||
            (!$bios && !self::accepts($system, $name))) {
            throw new FileManagerException('Arquivo de jogo indisponível.', 404);
        }
        $base = AppLibraryFolders::directory($files, $user, $root);
        $directory = rtrim($base, '/\\') . '/' . $folder;
        $relative = $bios ? '/bios/' . $name : '/' . $name;
        if ($bios && ($name === '' || self::firmware($directory) !== $name)) {
            throw new FileManagerException('BIOS indisponível.', 404);
        }
        [$location, , $path] = $files->resolveVirtualPath($root . '/' . $folder . $relative, $user);
        if (!self::directPath($directory . $relative) || (!$bios && !$location->acceptsFile($name)) ||
            !is_file($path) || !is_readable($path)) {
            throw new FileManagerException('Arquivo de jogo indisponível.', 404);
        }
        return $path;
    }
}
