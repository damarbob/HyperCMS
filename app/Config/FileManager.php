<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class FileManager extends BaseConfig
{
    /**
     * We can use placeholders like "{FCPATH}/foo/bar"
     * or "{ROOTPATH}/baz" – they'll be normalized.
     * 
     * One root is used in every environment, so development never exposes more than production.
     * The name `productionPath` is kept so an existing `fileManager.productionPath` setting still applies.
     * A root that is the project folder, or a folder above it, is replaced by the public folder.
     *
     * @IMPORTANT:
     * The directory is created when it is missing.
     */
    public string $productionPath = '{FCPATH}'; // The public folder, or a folder inside it such as '{FCPATH}uploads'.

    /**
     * The extensions a file uploaded with an entry or from the page editor may be stored under.
     *
     * Those uploads land in the web root, so a type a browser runs as a page, such as html, xml or svg,
     * is left out on purpose. Add a type here when a site needs another one.
     */
    public array $uploadExtensions = [
        // Pictures
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'ico', 'tif', 'tiff', 'heic', 'heif', 'psd', 'ai', 'eps',
        // Sound and video
        'mp3', 'wav', 'ogg', 'oga', 'opus', 'm4a', 'aac', 'flac', 'mid', 'midi',
        'mp4', 'm4v', 'webm', 'mov', 'qt', 'avi', 'mkv', 'mpg', 'mpeg', 'ogv', '3gp',
        // Documents
        'pdf', 'txt', 'csv', 'tsv', 'md', 'log', 'json', 'rtf', 'epub', 'ics', 'vcf',
        'doc', 'docx', 'dot', 'dotx', 'xls', 'xlsx', 'xlt', 'xltx', 'ppt', 'pptx', 'pps', 'ppsx', 'potx',
        'odt', 'ods', 'odp', 'odg',
        // Archives
        'zip', 'rar', '7z', 'gz', 'tgz', 'tar', 'bz2',
        // Fonts, styles and scripts of a site
        'woff', 'woff2', 'ttf', 'otf', 'eot', 'css', 'js',
        // A file whose content is not recognised is stored as this, and a browser only downloads it
        'bin',
    ];

    /**
     * The types in `$uploadExtensions` whose real files PHP's content detection often cannot name. For these the
     * extension of the sent file is kept. An upload of any other type is refused when its content has no name.
     */
    public array $uploadExtensionsKeptByName = [
        'txt', 'md', 'css', 'js', 'vcf',
        'doc', 'dot', 'dotx', 'xls', 'xlt', 'xltx', 'ppt', 'pps', 'ppsx', 'potx', 'odt', 'ods', 'odp', 'odg', 'epub',
        'heic', 'heif', 'avif', 'm4v', 'mkv', 'aac', 'flac',
        '7z', 'gz', 'tgz', 'tar', 'bz2',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
    ];

    public function __construct()
    {
        parent::__construct();

        // Normalize the path on instantiation
        $this->productionPath = $this->normalizePath($this->productionPath);
    }

    /**
     * Replace placeholders {FCPATH}, {ROOTPATH} with their constants,
     * then turn all "/" into DIRECTORY_SEPARATOR.
     */
    protected function normalizePath(string $path): string
    {
        // 1) Replace {FCPATH} or {ROOTPATH} via regex callback
        $path = preg_replace_callback(
            '/\{(FCPATH|ROOTPATH)\}/',
            function ($matches) {
                // $matches[1] is either "FCPATH" or "ROOTPATH"
                return defined($matches[1]) ? constant($matches[1]) : $matches[0];
            },
            $path
        );

        // 2) Convert any forward slashes to DIRECTORY_SEPARATOR
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }
}
