<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Article;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ArticleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $allowManualMeta = (bool) $options['allow_manual_metadata_edit'];
        $aiLocked = !$allowManualMeta;

        $seoAttrs = [
            'rows' => 4,
            'class' => 'input input-area'.($aiLocked ? ' input-readonly' : ''),
            'data-ai-field' => 'seo',
        ];
        if ($aiLocked) {
            $seoAttrs['readonly'] = 'readonly';
        }

        $socialAttrs = [
            'rows' => 10,
            'class' => 'input input-area input-mono'.($aiLocked ? ' input-readonly' : ''),
            'data-ai-field' => 'social',
            'spellcheck' => 'false',
        ];
        if ($aiLocked) {
            $socialAttrs['readonly'] = 'readonly';
        }

        $metadataRowSuffix = $aiLocked ? ' form-row--metadata-locked' : ' form-row--metadata-editable';

        $builder
            ->add('title', TextType::class, [
                'label' => 'Título',
                'row_attr' => ['class' => 'form-row'],
                'attr' => [
                    'class' => 'input',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('content', TextareaType::class, [
                'label' => 'Cuerpo del artículo',
                'row_attr' => ['class' => 'form-row'],
                'attr' => [
                    'rows' => 16,
                    'class' => 'input input-area',
                ],
            ])
            ->add('seoDescription', TextareaType::class, [
                'label' => 'Meta descripción (SEO)',
                'required' => false,
                'row_attr' => ['class' => 'form-row form-row--metadata'.$metadataRowSuffix],
                'attr' => $seoAttrs,
            ])
            ->add(
                $builder->create('socialPosts', TextareaType::class, [
                    'label' => 'Publicaciones sociales (JSON)',
                    'required' => false,
                    'row_attr' => ['class' => 'form-row form-row--metadata'.$metadataRowSuffix],
                    'attr' => $socialAttrs,
                ])->addModelTransformer(new CallbackTransformer(
                    /** @param array<string, mixed>|null $v */
                    fn (?array $v): string => $v === null || $v === [] ? '' : json_encode($v, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
                    function (?string $s): ?array {
                        if ($s === null || trim($s) === '') {
                            return null;
                        }

                        /** @var mixed $decoded */
                        $decoded = json_decode(trim($s), true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($decoded)) {
                            return null;
                        }

                        /** @var array<string, mixed> $decoded */
                        return $decoded;
                    }
                ))
            );

        if ($allowManualMeta) {
            $builder->add('metadataTouched', HiddenType::class, [
                'mapped' => false,
                'required' => false,
                'data' => '0',
                'attr' => ['data-metadata-touched' => '1'],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Article::class,
            'allow_manual_metadata_edit' => false,
        ]);
        $resolver->setAllowedTypes('allow_manual_metadata_edit', 'bool');
    }
}
