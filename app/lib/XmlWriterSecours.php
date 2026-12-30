<?php
// Le PHP embarqué pour Mac n'a pas l'extension « xmlwriter », nécessaire pour créer des fichiers Excel.
// Remplacement limité à ce qu'utilisent PhpSpreadsheet et PhpWord. Sans effet si l'extension est présente.
declare(strict_types=1);

if (!class_exists('XMLWriter', false)) {
    class XMLWriter
    {
        private string $sortie = '';
        private ?string $fichier = null;
        private array $pile = [];
        private bool $ouvert = false; // balise de début pas encore fermée par « > »

        public function openMemory(): bool { $this->sortie = ''; $this->fichier = null; return true; }
        public function openUri(string $uri): bool { $this->fichier = $uri; $this->sortie = ''; return file_put_contents($uri, '') !== false; }
        public function setIndent(bool $enable): bool { return true; } // mise en forme sans importance
        public function setIndentString(string $indentation): bool { return true; }
        public function startDocument(?string $version = '1.0', ?string $encoding = null, ?string $standalone = null): bool
        {
            return $this->ajouter('<?xml version="' . ($version ?? '1.0') . '"' . ($encoding ? " encoding=\"$encoding\"" : '') . ($standalone ? " standalone=\"$standalone\"" : '') . "?>\n");
        }
        public function endDocument(): bool { while ($this->pile) $this->endElement(); return $this->ajouter("\n"); }
        public function startElement(string $name): bool
        {
            $this->fermerBalise();
            $this->pile[] = $name;
            $this->ouvert = true;
            return $this->ajouter("<$name");
        }
        public function startElementNs(?string $prefix, string $name, ?string $namespace): bool
        {
            $this->startElement($prefix === null ? $name : "$prefix:$name");
            return $namespace === null || $this->writeAttribute($prefix === null ? 'xmlns' : "xmlns:$prefix", $namespace);
        }
        public function endElement(): bool
        {
            if (!$this->pile) return false;
            $nom = array_pop($this->pile);
            if ($this->ouvert) { $this->ouvert = false; return $this->ajouter('/>'); }
            return $this->ajouter("</$nom>");
        }
        public function fullEndElement(): bool { $this->fermerBalise(); return $this->endElement(); }
        public function writeAttribute(string $name, string $value): bool
        {
            if (!$this->ouvert) return false;
            return $this->ajouter(" $name=\"" . strtr(self::echapper($value), ["\n" => '&#10;', "\r" => '&#13;', "\t" => '&#9;']) . '"');
        }
        public function writeAttributeNs(?string $prefix, string $name, ?string $namespace, string $value): bool
        {
            return $this->writeAttribute($prefix === null ? $name : "$prefix:$name", $value) && ($namespace === null || $this->writeAttribute("xmlns:$prefix", $namespace));
        }
        public function writeElement(string $name, ?string $content = null): bool
        {
            $this->startElement($name);
            if ($content !== null) $this->text($content);
            return $this->endElement();
        }
        public function writeElementNs(?string $prefix, string $name, ?string $namespace, ?string $content = null): bool
        {
            $this->startElementNs($prefix, $name, $namespace);
            if ($content !== null) $this->text($content);
            return $this->endElement();
        }
        public function text(string $content): bool { $this->fermerBalise(); return $this->ajouter(strtr(self::echapper($content), ["\r" => '&#13;'])); }
        public function writeRaw(string $content): bool { $this->fermerBalise(); return $this->ajouter($content); }
        public function writeCdata(string $content): bool { return $this->writeRaw("<![CDATA[$content]]>"); }
        public function writeComment(string $content): bool { return $this->writeRaw("<!--$content-->"); }
        public function outputMemory(bool $flush = true): string { $s = $this->sortie; if ($flush) $this->sortie = ''; return $s; }
        public function flush(bool $empty = true): string|int
        {
            if ($this->fichier === null) return $this->outputMemory($empty);
            $n = strlen($this->sortie);
            if ($n) file_put_contents($this->fichier, $this->sortie, FILE_APPEND);
            $this->sortie = '';
            return $n;
        }

        private static function echapper(string $s): string { return strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']); }
        private function fermerBalise(): void { if ($this->ouvert) { $this->ouvert = false; $this->sortie .= '>'; } }
        private function ajouter(string $s): bool
        {
            $this->sortie .= $s;
            if ($this->fichier !== null && strlen($this->sortie) > 1 << 20) $this->flush();
            return true;
        }
    }
}
