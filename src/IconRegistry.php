<?php

declare(strict_types=1);

/**
 * EvdirIconRegistry — the extension → icon-category whitelist.
 *
 * The icon system (docs/plans/03-design.md §4) renders every file-type glyph
 * as a CSS `mask-image` on a `<span class="ficon ficon-<slug>">`. This class
 * is the single source of truth for the *extension → category slug* mapping
 * (§4.3) and the human-readable *type label* per category (§3.8). It does NOT
 * hold any SVG bytes: the 30 glyphs live in src/assets/icons/<slug>.svg and
 * build.php emits their base64 data-URIs into 07-icons.css (§4.5). Keeping the
 * category set as a whitelist here is also what closes the "raw extension into
 * a class attribute" XSS (docs/plans/02-security.md V13): the template only
 * ever prints a slug returned by category(), never an attacker's extension.
 *
 * Tie-breaks (documented in §4.3):
 *  - `.ts`   → web       (TypeScript is far more common here than MPEG-TS)
 *  - `.key`  → key       (PEM key material, not Keynote — the safer default)
 *  - `.wasm` → web       (a web technology in this tool's context)
 *  - `.bin`  → disk-image (bin/cue disc images; ambiguous with raw binaries)
 * Extensionless / dotfile basenames (dockerfile, makefile, .gitignore, .env,
 * .editorconfig, license, readme) are matched on the full lowercased basename
 * before the extension table.
 *
 * Directories are assigned 'folder' by the caller (the listing), never here.
 */
final class EvdirIconRegistry
{
    /**
     * The 30 category slugs, in the design §4.2 order. Every slug MUST have a
     * matching src/assets/icons/<slug>.svg — build.php asserts this both ways.
     *
     * @return list<string>
     */
    public static function categories(): array
    {
        return [
            'folder', 'image', 'image-vector', 'image-raw', 'video', 'audio',
            'archive', 'code', 'web', 'data', 'config', 'spreadsheet',
            'document', 'pdf', 'presentation', 'text', 'markup-doc', 'notebook',
            'ebook', 'font', 'design', '3d', 'cad', 'database', 'disk-image',
            'certificate', 'key', 'executable', 'package', 'generic',
        ];
    }

    /**
     * Map a file extension (or a full dotfile/extensionless basename) to one of
     * the 30 category slugs. Unknown or null input → 'generic'. Case-insensitive.
     *
     * @param string|null $extension e.g. 'pdf', 'JPG', '.gitignore', 'dockerfile'.
     */
    public static function category(?string $extension): string
    {
        if ($extension === null) {
            return 'generic';
        }

        $key = strtolower(trim($extension));
        if ($key === '') {
            return 'generic';
        }

        // 1. Full-basename matches (dotfiles / extensionless) take priority so
        //    e.g. '.gitignore' and 'makefile' resolve before the ext table.
        $basenames = self::basenameMap();
        if (isset($basenames[$key])) {
            return $basenames[$key];
        }

        // 2. Strip a single leading dot so other dotfiles (e.g. '.gitattributes')
        //    fall through to their extension entry.
        $key = ltrim($key, '.');
        if ($key === '') {
            return 'generic';
        }

        // 3. Extension table (the bulk of §4.3).
        return self::extensionMap()[$key] ?? 'generic';
    }

    /**
     * A human, screen-reader-friendly type label for a category slug. Feeds the
     * accessible Type column (design §3.7/§3.8) so file type is conveyed
     * non-visually. Any unrecognised slug degrades to the generic 'File'.
     */
    public static function label(string $category): string
    {
        return match ($category) {
            'folder'       => 'Folder',
            'image'        => 'Image',
            'image-vector' => 'Vector image',
            'image-raw'    => 'Raw image',
            'video'        => 'Video',
            'audio'        => 'Audio',
            'archive'      => 'Archive',
            'code'         => 'Source code',
            'web'          => 'Web document',
            'data'         => 'Data file',
            'config'       => 'Configuration file',
            'spreadsheet'  => 'Spreadsheet',
            'document'     => 'Document',
            'pdf'          => 'PDF document',
            'presentation' => 'Presentation',
            'text'         => 'Text file',
            'markup-doc'   => 'Markup document',
            'notebook'     => 'Notebook',
            'ebook'        => 'E-book',
            'font'         => 'Font',
            'design'       => 'Design file',
            '3d'           => '3D model',
            'cad'          => 'CAD drawing',
            'database'     => 'Database',
            'disk-image'   => 'Disk image',
            'certificate'  => 'Certificate',
            'key'          => 'Key file',
            'executable'   => 'Executable',
            'package'      => 'Package',
            default        => 'File',
        };
    }

    /**
     * Full lowercased-basename → category overrides (checked before the
     * extension table). See the class docblock for the documented set.
     *
     * @return array<string, string>
     */
    private static function basenameMap(): array
    {
        return [
            'dockerfile'    => 'config',
            'makefile'      => 'config',
            '.gitignore'    => 'config',
            '.env'          => 'config',
            '.editorconfig' => 'config',
            'license'       => 'document',
            'readme'        => 'markup-doc',
        ];
    }

    /**
     * The full extension → category table (design §4.3), flattened from the
     * per-category source lists. Built once and memoised. Ambiguous extensions
     * (ts, key, wasm, bin) are resolved by the explicit overrides at the end.
     *
     * @return array<string, string>
     */
    private static function extensionMap(): array
    {
        /** @var array<string, string>|null $flat */
        static $flat = null;
        if ($flat !== null) {
            return $flat;
        }

        $groups = [
            'image' => [
                'jpg', 'jpeg', 'png', 'gif', 'bmp', 'tiff', 'tif', 'webp',
                'avif', 'heic', 'heif', 'jxl', 'ico', 'apng',
            ],
            'image-vector' => ['svg', 'eps'],
            'image-raw' => ['raw', 'cr2', 'cr3', 'nef', 'arw', 'dng', 'orf', 'rw2', 'raf'],
            'video' => [
                'mp4', 'm4v', 'mkv', 'webm', 'mov', 'avi', 'wmv', 'flv', 'mpg',
                'mpeg', 'm2ts', 'ogv', '3gp', 'av1', 'hevc', 'h264', 'h265',
            ],
            'audio' => [
                'mp3', 'wav', 'flac', 'aac', 'ogg', 'oga', 'opus', 'm4a', 'wma',
                'aiff', 'aif', 'alac', 'mid', 'midi', 'amr',
            ],
            'archive' => [
                'zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', '7z', 'rar', 'xz',
                'txz', 'zst', 'zstd', 'br', 'lz4', 'lz', 'lzma', 'cab', 'arj',
                'z', 'cpio', 'pax',
            ],
            'package' => [
                'deb', 'rpm', 'apk', 'appimage', 'snap', 'flatpak', 'pkg', 'dmg',
                'msi', 'msix', 'nupkg', 'whl', 'jar', 'war', 'ear', 'gem',
                'crate', 'vsix', 'xpi', 'crx',
            ],
            'code' => [
                'c', 'h', 'cpp', 'cc', 'cxx', 'hpp', 'cs', 'java', 'kt', 'kts',
                'scala', 'clj', 'cljs', 'cljc', 'ex', 'exs', 'erl', 'go', 'rs',
                'rb', 'py', 'pyi', 'pyc', 'php', 'phtml', 'pl', 'pm', 'lua', 'r',
                'jl', 'dart', 'swift', 'zig', 'nim', 'hs', 'ml', 'fs', 'fsx',
                'groovy', 'gradle', 'sh', 'bash', 'zsh', 'fish', 'ps1', 'bat',
                'cmd', 'vb', 'vbs', 'asm', 's', 'd', 'cr', 'v', 'sol', 'move',
            ],
            'web' => [
                'html', 'htm', 'xhtml', 'css', 'scss', 'sass', 'less', 'styl',
                'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue', 'svelte', 'astro',
                'wasm', 'coffee', 'elm',
            ],
            'data' => [
                'json', 'jsonc', 'json5', 'ndjson', 'geojson', 'xml', 'yaml',
                'yml', 'toml', 'csv', 'tsv', 'parquet', 'avro', 'arrow', 'orc',
                'proto', 'graphql', 'gql',
            ],
            'config' => [
                'ini', 'cfg', 'conf', 'env', 'properties', 'editorconfig',
                'gitignore', 'gitattributes', 'dockerignore', 'npmrc', 'babelrc',
                'eslintrc', 'prettierrc', 'lock', 'dockerfile', 'tf', 'tfvars',
                'tfstate', 'hcl', 'nix', 'nomad',
            ],
            'spreadsheet' => ['xls', 'xlsx', 'xlsm', 'xlsb', 'ods', 'numbers'],
            'document' => ['doc', 'docx', 'odt', 'rtf', 'pages', 'wpd'],
            'pdf' => ['pdf'],
            'presentation' => ['ppt', 'pptx', 'pps', 'ppsx', 'odp'],
            'text' => ['txt', 'log', 'text', 'me', 'nfo', 'diff', 'patch'],
            'markup-doc' => [
                'md', 'mdx', 'markdown', 'rst', 'adoc', 'asciidoc', 'org', 'tex',
                'texi', 'wiki',
            ],
            'notebook' => ['ipynb', 'rmd', 'qmd'],
            'ebook' => ['epub', 'mobi', 'azw', 'azw3', 'fb2', 'djvu', 'cbz', 'cbr'],
            'font' => ['woff', 'woff2', 'ttf', 'otf', 'eot', 'pfb', 'pfa', 'fon'],
            'design' => [
                'fig', 'sketch', 'xd', 'ai', 'psd', 'psb', 'indd', 'afdesign',
                'afphoto', 'xcf', 'clip', 'procreate',
            ],
            '3d' => [
                'blend', 'obj', 'stl', 'gltf', 'glb', 'fbx', 'dae', '3ds', 'ply',
                'usd', 'usdz', '3mf', 'abc',
            ],
            'cad' => [
                'dwg', 'dxf', 'step', 'stp', 'iges', 'igs', 'sldprt', 'sldasm',
                'f3d', 'skp',
            ],
            'database' => [
                'db', 'sqlite', 'sqlite3', 'db3', 'mdb', 'accdb', 'sql', 'dump',
                'bak', 'myd', 'frm',
            ],
            'disk-image' => [
                'iso', 'img', 'vhd', 'vhdx', 'vmdk', 'qcow2', 'bin', 'cue',
                'nrg', 'toast',
            ],
            'certificate' => ['pem', 'crt', 'cer', 'der', 'p7b', 'p7c'],
            'key' => ['pfx', 'p12', 'gpg', 'pgp', 'asc', 'kdbx', 'keystore', 'jks'],
            'executable' => [
                'exe', 'dll', 'so', 'dylib', 'com', 'run', 'out', 'o', 'a',
                'lib', 'elf', 'app',
            ],
        ];

        $out = [];
        foreach ($groups as $category => $exts) {
            foreach ($exts as $ext) {
                $out[$ext] = $category;
            }
        }

        // Explicit tie-break overrides (applied last so they always win).
        $out['ts'] = 'web';    // TypeScript, not MPEG-TS video
        $out['key'] = 'key';   // PEM key material, not Keynote
        $out['wasm'] = 'web';  // WebAssembly as a web asset
        $out['bin'] = 'disk-image'; // bin/cue disc image

        return $flat = $out;
    }
}
