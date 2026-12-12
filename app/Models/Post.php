<?php

namespace App\Models;

use DOMDocument;
use DOMNode;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use MongoDB\Laravel\Eloquent\Model;

class Post extends Model
{
    protected $connection = 'mongodb';

    protected $fillable = ['code', 'thumbnail', 'title', 'slug', 'summary', 'content', 'published_at'];

    protected $casts = ['published_at' => 'datetime'];

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($post) {
            $post->slug ??= Str::slug($post->title).'-'.now()->timestamp;
        });
    }

    public function formattedContent(): HtmlString
    {
        $document = new DOMDocument;
        $document->loadHTML('<meta charset="utf-8"><body>'.$this->content.'</body>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        return new HtmlString($this->formatChildren($document->getElementsByTagName('body')->item(0)));
    }

    private function formatChildren(?DOMNode $parent): string
    {
        $html = '';
        foreach ($parent?->childNodes ?? [] as $node) {
            $tag = $node->nodeName;
            if ($node->nodeType === XML_TEXT_NODE) {
                $html .= e($node->nodeValue);
            } elseif ($tag === 'br') {
                $html .= '<br>';
            } elseif (in_array($tag, ['p', 'strong', 'em', 'b', 'i', 'u', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote'], true)) {
                $html .= '<'.$tag.'>'.$this->formatChildren($node).'</'.$tag.'>';
            } elseif ($node->nodeType === XML_ELEMENT_NODE && ! in_array($tag, ['script', 'style', 'iframe', 'svg', 'object'], true)) {
                $html .= $this->formatChildren($node);
            }
        }

        return $html;
    }

    // Ảnh bìa trong storage/app/public/posts; bài chưa có ảnh thì dùng ảnh mặc định
    public function getThumbnailUrlAttribute(): string
    {
        if ($this->thumbnail) {
            if (is_file(public_path('storage/posts/'.$this->thumbnail))) {
                return asset('storage/posts/'.$this->thumbnail);
            }
            if (is_file(public_path('images/'.$this->thumbnail))) {
                return asset('images/'.$this->thumbnail);
            }

            return asset('storage/posts/'.$this->thumbnail);
        }

        return asset('images/slide-giao-hoa-2h.jpg');
    }

    // Ngày đăng dạng dd/mm/yyyy (chưa có published_at thì lấy ngày tạo)
    public function getDisplayDateAttribute(): string
    {
        return optional($this->published_at ?? $this->created_at)->format('d/m/Y') ?? '';
    }

    // Đoạn tóm tắt: dùng summary nếu có, không thì bỏ thẻ HTML của nội dung rồi cắt ngắn
    public function getExcerptAttribute(): string
    {
        $text = $this->summary ?: strip_tags((string) $this->content);

        return Str::limit(trim(preg_replace('/\s+/', ' ', $text)), 186);
    }
}
