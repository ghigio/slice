<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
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
                'attr' => ['maxlength' => 60, 'autocomplete' => 'off', 'class' => 'form-control-lg', 'data-fill-target' => 'field'],
            ])
            ->add('note', TextareaType::class, [
                'label' => 'Note, facoltative',
                'required' => false,
                'help' => 'Arriva al pizzaiolo così come la scrivi. Massimo 200 caratteri.',
                'attr' => ['maxlength' => 200, 'rows' => 3, 'placeholder' => 'senza basilico, ben cotta…', 'data-note-price-target' => 'note', 'data-action' => 'note-price#update', 'autofocus' => true, 'class' => 'form-control-lg'],
            ]);
        if ($options['as_organizer']) {
            $builder->add('price', TextType::class, [
                'label' => 'Prezzo (€), facoltativo',
                'required' => false,
                'help' => 'Se non lo conosci lascialo vuoto e completalo dal riquadro «Pizze senza prezzo».',
                'attr' => ['inputmode' => 'decimal', 'placeholder' => '7,50', 'class' => 'form-control-lg', 'data-note-price-target' => 'price', 'data-action' => 'note-price#typed'],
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
