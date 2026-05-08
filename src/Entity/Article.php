<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ArticleRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: ArticleRepository::class)]
class Article
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[Assert\NotBlank]
    #[ORM\Column(length: 255)]
    private string $title = '';

    #[Assert\NotBlank]
    #[ORM\Column(type: Types::TEXT)]
    private string $content = '';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $seoDescription = null;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $socialPosts = null;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $humanEdited = false;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getSeoDescription(): ?string
    {
        return $this->seoDescription;
    }

    public function setSeoDescription(?string $seoDescription): static
    {
        $this->seoDescription = $seoDescription;

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getSocialPosts(): ?array
    {
        return $this->socialPosts;
    }

    /** @param array<string, mixed>|null $socialPosts */
    public function setSocialPosts(?array $socialPosts): static
    {
        $this->socialPosts = $socialPosts;

        return $this;
    }

    public function isHumanEdited(): bool
    {
        return $this->humanEdited;
    }

    public function setHumanEdited(bool $humanEdited): static
    {
        $this->humanEdited = $humanEdited;

        return $this;
    }
}
