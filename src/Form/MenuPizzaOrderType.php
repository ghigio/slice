<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Persona, nota e (solo organizzatore) prezzo della pizza scelta dal menu; le regole sono in PizzaOrdering. */
final class MenuPizzaOrderType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('person', TextType::class, [
                'label' => 'Persona',
                'required' => false,
                'attr' => ['maxlength' => 60, 'autocomplete' => 'off', 'list' => 'menu-pizza-persons', 'class' => 'form-control-lg'],
            ])
            ->add('note', TextType::class, [
                'label' => 'Note, facoltative',
                'required' => false,
                'attr' => ['maxlength' => 200, 'autocomplete' => 'off', 'placeholder' => 'senza basilico, ben cotta…', 'autofocus' => true],
            ]);
        if ($options['as_organizer']) {
            $builder->add('price', TextType::class, [
                'label' => 'Prezzo (€), facoltativo',
                'required' => false,
                'help' => 'Se non lo conosci lascialo vuoto e completalo dal riquadro «Pizze senza prezzo».',
                'attr' => ['inputmode' => 'decimal', 'placeholder' => '7,50', 'class' => 'form-control-lg'],
            ]);
        }
        $builder->add('submit', SubmitType::class, [
            'label' => 'Aggiungi pizza',
            'attr' => ['class' => 'btn btn-primary btn-lg w-100'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        // Un prezzo inviato da un gruppo si ignora, senza rifiutare l'ordine.
        $resolver->setDefaults(['as_organizer' => false, 'allow_extra_fields' => true]);
        $resolver->setAllowedTypes('as_organizer', 'bool');
    }
}
