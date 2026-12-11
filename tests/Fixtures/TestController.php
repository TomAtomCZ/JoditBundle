<?php

namespace TomAtom\JoditBundle\Tests\Fixtures;

use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Response;
use TomAtom\JoditBundle\Form\Type\JoditType;
use Twig\Environment;

/**
 * Forms with Jodit fields: the default one, a preset with own options and a collection (with a prototype), and a form
 * with only a collection
 */
class TestController
{
    public function __construct(private readonly FormFactoryInterface $formFactory, private readonly Environment $twig)
    {
    }

    public function __invoke(): Response
    {
        $form = $this->formFactory->createNamedBuilder('test', FormType::class, ['body' => '<p>Text</p>', 'items' => []])
            ->add('body', JoditType::class)
            ->add('perex', JoditType::class, ['config' => 'simple', 'required' => false, 'jodit_options' => ['minHeight' => 50]])
            ->add('plain', JoditType::class, ['file_browser' => false, 'required' => false])
            ->add('items', CollectionType::class, ['entry_type' => JoditType::class, 'allow_add' => true])
            ->getForm();

        return new Response($this->twig->render('form.html.twig', ['form' => $form->createView()]));
    }

    /**
     * The only Jodit fields are in the prototype of an empty collection
     */
    public function collection(): Response
    {
        $form = $this->formFactory->createNamedBuilder('test', FormType::class, ['items' => []])
            ->add('items', CollectionType::class, ['entry_type' => JoditType::class, 'allow_add' => true])
            ->getForm();

        return new Response($this->twig->render('form.html.twig', ['form' => $form->createView()]));
    }
}
