<?php

use App\Modules\Core\Contracts\Enums\ClientStatus;
use Illuminate\View\ViewException;
use Tests\Feature\Design\Support\Html;

/**
 * Makes old() return $input, as after a failed form submission.
 *
 * @param  array<string, mixed>  $input
 */
function withOldInput(array $input): void
{
    $session = app('session.store');
    $session->put('_old_input', $input);
    request()->setLaravelSession($session);
}

/**
 * Declarations of the unlayered app.css rule whose selector is exactly
 * $selector, whitespace collapsed; empty when there is no such rule.
 */
function appCssRule(string $selector): string
{
    $css = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(resource_path('css/app.css')));

    return preg_match('/(?:^|[};\/]) ?'.preg_quote($selector, '/').' \{([^{}]*)\}/', $css, $match) === 1 ? trim($match[1]) : '';
}

describe('touch targets', function () {
    it('makes the whole checkbox row a 44 px target, with a mouse too', function () {
        $html = Html::parse((string) $this->blade('<x-ui.checkbox name="activo" label="Activo" />'));

        // The rules below select these elements: keep the markup and the css in step.
        $html->one('//*[@data-part="field"]/*[contains(@class,"ryr-check")]/label[contains(@class,"ryr-check__label")]');
        $html->one('//*[@data-part="field"]/*[contains(@class,"ryr-check")]/input[contains(@class,"ryr-check__input")]');

        expect(appCssRule("[data-part='field'] > .ryr-check > .ryr-check__label"))
            ->toContain('min-height: var(--spacing-touch);', 'align-self: stretch;', 'display: flex;', 'align-items: center;');
    });

    it('gives the ryr/ui input and select a 44 px floor', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.input name="nit" label="NIT" /><x-ui.select name="estado" label="Estado" :options="[\'a\' => \'A\']" />',
        ));

        expect($html->count('//*[@data-part="control"]/*[self::input or self::select][contains(@class,"ryr-input")]'))->toBe(2)
            ->and(appCssRule("[data-part='control'] > :is(input, select).ryr-input"))->toContain('min-height: var(--spacing-touch);');
    });
});

describe('<x-ui.input>', function () {
    it('labels the input and derives its id from the name', function () {
        $html = Html::parse((string) $this->blade('<x-ui.input name="clientes[0][email]" label="Correo del cliente" type="email" />'));

        $input = $html->labelledControl('Correo del cliente');

        expect($input->nodeName)->toBe('input')
            ->and($input->getAttribute('id'))->toBe('clientes-0-email')
            ->and($input->getAttribute('name'))->toBe('clientes[0][email]')
            ->and($input->getAttribute('type'))->toBe('email')
            ->and($input->hasAttribute('aria-invalid'))->toBeFalse()
            ->and($input->hasAttribute('required'))->toBeFalse();
    });

    it('uses text inputs by default and keeps a given id', function () {
        $input = Html::parse((string) $this->blade('<x-ui.input name="nit" label="NIT" id="cliente-nit" />'))->labelledControl('NIT');

        expect($input->getAttribute('type'))->toBe('text')
            ->and($input->getAttribute('id'))->toBe('cliente-nit');
    });

    it('describes the input with its hint and marks validation errors', function () {
        $this->withViewErrors(['clientes.0.email' => 'Escribe un correo válido.']);

        $html = Html::parse((string) $this->blade(
            '<x-ui.input name="clientes[0][email]" label="Correo" hint="Le llegan los estados de cuenta." />',
        ));

        $input = $html->labelledControl('Correo');

        expect($input->getAttribute('aria-invalid'))->toBe('true')
            ->and($html->descriptionsOf($input))->toBe(['Le llegan los estados de cuenta.', 'Escribe un correo válido.']);
    });

    it('keeps an aria-describedby given by the caller', function () {
        $html = Html::parse((string) $this->blade(
            '<p id="nota">Nota general</p><x-ui.input name="valor" label="Valor" hint="Sin decimales." aria-describedby="nota" />',
        ));

        expect($html->descriptionsOf($html->labelledControl('Valor')))->toBe(['Nota general', 'Sin decimales.']);
    });

    it('shows the value, and old input after a failed submit', function () {
        $fresh = Html::parse((string) $this->blade('<x-ui.input name="nombre" label="Nombre" value="Ferretería El Tornillo" />'));

        withOldInput(['nombre' => 'Ferretería La Tuerca', 'clientes' => [['email' => 'pagos@tuerca.co']]]);

        $submitted = Html::parse((string) $this->blade('<x-ui.input name="nombre" label="Nombre" value="Ferretería El Tornillo" />'));
        $nested = Html::parse((string) $this->blade('<x-ui.input name="clientes[0][email]" label="Correo" />'));

        expect($fresh->labelledControl('Nombre')->getAttribute('value'))->toBe('Ferretería El Tornillo')
            ->and($submitted->labelledControl('Nombre')->getAttribute('value'))->toBe('Ferretería La Tuerca')
            ->and($nested->labelledControl('Correo')->getAttribute('value'))->toBe('pagos@tuerca.co');
    });

    it('never repopulates passwords', function () {
        withOldInput(['clave' => 'secreta']);

        $input = Html::parse((string) $this->blade('<x-ui.input name="clave" label="Clave" type="password" value="otra" />'))->labelledControl('Clave');

        expect($input->hasAttribute('value'))->toBeFalse();
    });

    it('supports required fields, hidden labels, affixes and extra attributes', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.input name="valor" label="Valor del compromiso" prefix="$" suffix="COP" :required="true" :label-hidden="true" inputmode="numeric" autocomplete="off" />',
        ));

        $input = $html->labelledControl('Valor del compromiso');

        expect($input->hasAttribute('required'))->toBeTrue()
            ->and($input->getAttribute('inputmode'))->toBe('numeric')
            ->and($input->getAttribute('autocomplete'))->toBe('off')
            ->and($html->text('//body'))->toBe('Valor del compromiso $ COP');
    });

    it('needs a name and a label', function (string $template) {
        expect(fn () => $this->blade($template))->toThrow(ViewException::class);
    })->with([
        'name' => '<x-ui.input label="Correo" />',
        'label' => '<x-ui.input name="correo" />',
    ]);

    it('keeps the field parts that the css and the module tests read', function () {
        $this->withViewErrors(['clientes.0.email' => 'Escribe un correo válido.']);

        $html = Html::parse((string) $this->blade(
            '<x-ui.input name="clientes[0][email]" label="Correo" hint="Le llegan los estados de cuenta." :required="true" />',
        ));

        $field = $html->one('//*[@data-part="field"]');

        expect($field->hasAttribute('data-invalid'))->toBeTrue()
            ->and($html->one('//*[@data-part="field"]/label')->getAttribute('for'))->toBe('clientes-0-email')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="control"]//input')->getAttribute('id'))->toBe('clientes-0-email')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="hint"]')->getAttribute('id'))->toBe('clientes-0-email-hint')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="error"]')->getAttribute('id'))->toBe('clientes-0-email-error')
            ->and($html->text('//*[@data-part="error"]'))->toBe('Escribe un correo válido.')
            ->and($html->count('//*[@id="clientes-0-email-error"]'))->toBe(1);
    });

    it('has no invalid mark, hint or error when there is nothing to say', function () {
        $html = Html::parse((string) $this->blade('<x-ui.input name="nit" label="NIT" />'));

        expect($html->one('//*[@data-part="field"]')->hasAttribute('data-invalid'))->toBeFalse()
            ->and($html->labelledControl('NIT')->hasAttribute('aria-describedby'))->toBeFalse()
            ->and($html->count('//*[@data-part="hint" or @data-part="error"]'))->toBe(0);
    });

    it('hides the label from sight only', function () {
        $html = Html::parse((string) $this->blade('<x-ui.input name="buscar" label="Buscar cliente" type="search" :label-hidden="true" />'));

        expect($html->one('//label')->hasAttribute('data-visually-hidden'))->toBeTrue()
            ->and($html->labelledControl('Buscar cliente')->getAttribute('type'))->toBe('search');
    });

    it('renders the ryr/ui control for plain inputs', function () {
        $html = Html::parse((string) $this->blade('<x-ui.input name="fecha" label="Fecha" type="date" class="w-40" data-filtro="fecha" disabled />'));

        $input = $html->labelledControl('Fecha');

        expect(explode(' ', $input->getAttribute('class')))->toContain('ryr-input', 'w-40')
            ->and($input->getAttribute('data-filtro'))->toBe('fecha')
            ->and($input->hasAttribute('disabled'))->toBeTrue()
            ->and($html->one('//*[@data-part="field"]')->getAttribute('class'))->toContain('ryr-field')
            ->and($html->one('//label')->getAttribute('class'))->toContain('ryr-label');
    });

    it('keeps file inputs and inputs with affixes on the local control', function (string $template, string $label) {
        $html = Html::parse((string) $this->blade($template));

        $input = $html->labelledControl($label);

        expect($input->getAttribute('class'))->not->toContain('ryr-input')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="control"]')->getAttribute('class'))->not->toContain('ryr-input');
    })->with([
        'file' => ['<x-ui.input name="archivos[]" type="file" label="Archivos" hint="PDF o imagen." :required="true" multiple accept=".pdf" />', 'Archivos'],
        'prefix' => ['<x-ui.input name="valor" label="Valor" prefix="$" />', 'Valor'],
        'suffix' => ['<x-ui.input name="dias" label="Días" suffix="días" />', 'Días'],
    ]);

    it('describes a file input like any other field', function () {
        $this->withViewErrors(['archivos' => 'Sube al menos un archivo.']);

        $html = Html::parse((string) $this->blade(
            '<x-ui.input name="archivos[]" type="file" label="Archivos" hint="PDF o imagen." :required="true" multiple accept=".pdf" />',
        ));

        $input = $html->labelledControl('Archivos');

        expect($input->getAttribute('type'))->toBe('file')
            ->and($input->getAttribute('id'))->toBe('archivos')
            ->and($input->getAttribute('name'))->toBe('archivos[]')
            ->and($input->hasAttribute('multiple'))->toBeTrue()
            ->and($input->hasAttribute('required'))->toBeTrue()
            ->and($input->getAttribute('accept'))->toBe('.pdf')
            ->and($input->getAttribute('aria-invalid'))->toBe('true')
            ->and($html->descriptionsOf($input))->toBe(['PDF o imagen.', 'Sube al menos un archivo.']);
    });
});

describe('<x-ui.select>', function () {
    it('labels the select and lists the options', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estado" label="Estado" :options="$options" placeholder="Todos" />',
            ['options' => ClientStatus::options()],
        ));

        $select = $html->labelledControl('Estado');
        $options = $html->all('//select/option');

        expect($select->nodeName)->toBe('select')
            ->and($options)->toHaveCount(count(ClientStatus::cases()) + 1)
            ->and($options[0]->getAttribute('value'))->toBe('')
            ->and(Html::clean($options[0]->textContent))->toBe('Todos')
            ->and(Html::clean($options[3]->textContent))->toBe('Vencida')
            ->and($html->count('//option[@selected]'))->toBe(0);
    });

    it('selects the option of an enum value', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estado" label="Estado" :options="$options" :value="$value" />',
            ['options' => ClientStatus::options(), 'value' => ClientStatus::Overdue],
        ));

        expect($html->one('//option[@selected]')->getAttribute('value'))->toBe('vencida');
    });

    it('prefers old input after a failed submit', function () {
        withOldInput(['filtros' => ['estado' => 'juridico']]);

        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="filtros[estado]" label="Estado" :options="$options" value="vencida" />',
            ['options' => ClientStatus::options()],
        ));

        expect($html->one('//option[@selected]')->getAttribute('value'))->toBe('juridico');
    });

    it('marks validation errors and describes the select', function () {
        $this->withViewErrors(['estado' => 'Elige un estado.']);

        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estado" label="Estado" :options="$options" hint="Solo estados manuales." :required="true" />',
            ['options' => ClientStatus::options()],
        ));

        $select = $html->labelledControl('Estado');

        expect($select->getAttribute('aria-invalid'))->toBe('true')
            ->and($select->hasAttribute('required'))->toBeTrue()
            ->and($html->descriptionsOf($select))->toBe(['Solo estados manuales.', 'Elige un estado.'])
            ->and($html->one('//*[@data-part="field"]')->hasAttribute('data-invalid'))->toBeTrue()
            ->and($html->one('//*[@data-part="field"]/label')->getAttribute('for'))->toBe('estado')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="control"]//select')->getAttribute('id'))->toBe('estado')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="error"]')->getAttribute('id'))->toBe('estado-error')
            ->and($html->text('//*[@data-part="error"]'))->toBe('Elige un estado.');
    });

    it('keeps the placeholder unselected when old input is empty', function () {
        withOldInput(['estado' => '']);

        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estado" label="Estado" :options="$options" placeholder="Todos" />',
            ['options' => ClientStatus::options()],
        ));

        expect($html->count('//option[@selected]'))->toBe(0);
    });

    it('renders the ryr/ui control for single selects', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estado" label="Estado" :options="$options" :label-hidden="true" class="w-48" />',
            ['options' => ClientStatus::options()],
        ));

        $select = $html->labelledControl('Estado');

        expect(explode(' ', $select->getAttribute('class')))->toContain('ryr-input', 'w-48')
            ->and($html->one('//label')->hasAttribute('data-visually-hidden'))->toBeTrue();
    });

    it('keeps multiple selects on the local control with every chosen option', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.select name="estados[]" label="Estados" :options="$options" :value="$value" multiple size="4" />',
            ['options' => ClientStatus::options(), 'value' => [ClientStatus::Overdue, ClientStatus::Defaulted]],
        ));

        $select = $html->labelledControl('Estados');
        $chosen = array_map(fn (DOMElement $option): string => $option->getAttribute('value'), $html->all('//option[@selected]'));

        expect($select->hasAttribute('multiple'))->toBeTrue()
            ->and($select->getAttribute('size'))->toBe('4')
            ->and($select->getAttribute('name'))->toBe('estados[]')
            ->and($select->getAttribute('class'))->not->toContain('ryr-input')
            ->and($chosen)->toBe([ClientStatus::Overdue->value, ClientStatus::Defaulted->value]);
    });
});

describe('<x-ui.checkbox>', function () {
    it('labels each checkbox of a list with its own id', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.checkbox name="clientes[]" value="C-001" label="Ferretería El Tornillo" />'
            .'<x-ui.checkbox name="clientes[]" value="C-002" label="Distribuciones Andina" />',
        ));

        $first = $html->labelledControl('Ferretería El Tornillo');
        $second = $html->labelledControl('Distribuciones Andina');

        expect($first->getAttribute('type'))->toBe('checkbox')
            ->and($first->getAttribute('value'))->toBe('C-001')
            ->and($second->getAttribute('value'))->toBe('C-002')
            ->and($first->getAttribute('id'))->not->toBe($second->getAttribute('id'));
    });

    it('sends 1 by default and is unchecked without old input', function () {
        $input = Html::parse((string) $this->blade('<x-ui.checkbox name="activo" label="Activo" />'))->labelledControl('Activo');

        expect($input->getAttribute('value'))->toBe('1')
            ->and($input->hasAttribute('checked'))->toBeFalse();
    });

    it('follows an explicit checked state', function () {
        $input = Html::parse((string) $this->blade('<x-ui.checkbox name="activo" label="Activo" :checked="true" />'))->labelledControl('Activo');

        expect($input->hasAttribute('checked'))->toBeTrue();
    });

    it('restores the checked state from old input, including lists', function () {
        withOldInput(['activo' => '1', 'clientes' => ['C-002']]);

        $html = Html::parse((string) $this->blade(
            '<x-ui.checkbox name="activo" label="Activo" />'
            .'<x-ui.checkbox name="clientes[]" value="C-001" label="Ferretería El Tornillo" />'
            .'<x-ui.checkbox name="clientes[]" value="C-002" label="Distribuciones Andina" />',
        ));

        expect($html->labelledControl('Activo')->hasAttribute('checked'))->toBeTrue()
            ->and($html->labelledControl('Ferretería El Tornillo')->hasAttribute('checked'))->toBeFalse()
            ->and($html->labelledControl('Distribuciones Andina')->hasAttribute('checked'))->toBeTrue();
    });

    it('prefers old input over an explicit checked state after a failed submit', function () {
        // The user unchecked "Activo" and checked C-002 before the form came back with errors.
        withOldInput(['nombre' => 'Ferretería', 'clientes' => ['C-002']]);

        $html = Html::parse((string) $this->blade(
            '<x-ui.checkbox name="activo" label="Activo" :checked="true" />'
            .'<x-ui.checkbox name="clientes[]" value="C-001" label="Ferretería El Tornillo" :checked="true" />'
            .'<x-ui.checkbox name="clientes[]" value="C-002" label="Distribuciones Andina" :checked="false" />',
        ));

        expect($html->labelledControl('Activo')->hasAttribute('checked'))->toBeFalse()
            ->and($html->labelledControl('Ferretería El Tornillo')->hasAttribute('checked'))->toBeFalse()
            ->and($html->labelledControl('Distribuciones Andina')->hasAttribute('checked'))->toBeTrue();
    });

    it('follows the explicit checked state when there is no old input', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.checkbox name="activo" label="Activo" :checked="true" />'
            .'<x-ui.checkbox name="clientes[]" value="C-001" label="Ferretería El Tornillo" :checked="false" />',
        ));

        expect($html->labelledControl('Activo')->hasAttribute('checked'))->toBeTrue()
            ->and($html->labelledControl('Ferretería El Tornillo')->hasAttribute('checked'))->toBeFalse();
    });

    it('marks validation errors of the list and describes the checkbox', function () {
        $this->withViewErrors(['clientes' => 'Elige al menos un cliente.']);

        $html = Html::parse((string) $this->blade('<x-ui.checkbox name="clientes[]" value="C-001" label="Ferretería El Tornillo" hint="Recibe el estado de cuenta." />'));

        $input = $html->labelledControl('Ferretería El Tornillo');

        expect($input->getAttribute('aria-invalid'))->toBe('true')
            ->and($html->descriptionsOf($input))->toBe(['Recibe el estado de cuenta.', 'Elige al menos un cliente.'])
            ->and($html->one('//*[@data-part="field"]')->hasAttribute('data-invalid'))->toBeTrue()
            ->and($html->one('//*[@data-part="error"]')->getAttribute('id'))->toBe('clientes-C-001-error')
            ->and($html->one('//*[@data-part="hint"]')->getAttribute('id'))->toBe('clientes-C-001-hint')
            ->and($html->text('//*[@data-part="error"]'))->toBe('Elige al menos un cliente.')
            ->and($html->count('//p'))->toBe(2);
    });

    it('gives values that are not id-safe a hashed id', function () {
        $html = Html::parse((string) $this->blade(
            '<x-ui.checkbox name="clientes[]" value="C900.123" label="Con punto" />'
            .'<x-ui.checkbox name="clientes[]" value="C900-123" label="Con guion" />',
        ));

        expect($html->labelledControl('Con punto')->getAttribute('id'))->toBe('clientes-C900-123-'.hash('crc32b', 'C900.123'))
            ->and($html->labelledControl('Con guion')->getAttribute('id'))->toBe('clientes-C900-123');
    });

    it('renders the ryr/ui checkbox and keeps caller attributes', function () {
        $html = Html::parse((string) $this->blade('<x-ui.checkbox name="activo" label="Activo" form="filtros" disabled />'));

        $input = $html->labelledControl('Activo');

        expect($input->getAttribute('class'))->toContain('ryr-check__input')
            ->and($input->getAttribute('form'))->toBe('filtros')
            ->and($input->hasAttribute('disabled'))->toBeTrue()
            ->and($html->one('//*[@data-part="field"]')->hasAttribute('data-invalid'))->toBeFalse()
            ->and($html->count('//*[@data-part="hint" or @data-part="error"]'))->toBe(0);
    });
});

describe('<x-ui.textarea>', function () {
    it('labels the textarea and shows its value', function () {
        $html = Html::parse((string) $this->blade('<x-ui.textarea name="observacion" label="Observación" value="Llamar el lunes." />'));

        $textarea = $html->labelledControl('Observación');

        expect($textarea->nodeName)->toBe('textarea')
            ->and($textarea->getAttribute('rows'))->toBe('4')
            ->and($textarea->textContent)->toBe('Llamar el lunes.');
    });

    it('prefers old input and takes the number of rows', function () {
        withOldInput(['observacion' => 'Pagará el viernes.']);

        $textarea = Html::parse((string) $this->blade('<x-ui.textarea name="observacion" label="Observación" value="Llamar el lunes." :rows="8" />'))
            ->labelledControl('Observación');

        expect($textarea->getAttribute('rows'))->toBe('8')
            ->and($textarea->textContent)->toBe('Pagará el viernes.');
    });

    it('marks validation errors and describes the textarea', function () {
        $this->withViewErrors(['observacion' => 'Escribe una observación.']);

        $html = Html::parse((string) $this->blade('<x-ui.textarea name="observacion" label="Observación" hint="Queda en la bitácora." :required="true" />'));

        $textarea = $html->labelledControl('Observación');

        expect($textarea->getAttribute('aria-invalid'))->toBe('true')
            ->and($textarea->hasAttribute('required'))->toBeTrue()
            ->and($html->descriptionsOf($textarea))->toBe(['Queda en la bitácora.', 'Escribe una observación.'])
            ->and($html->one('//*[@data-part="field"]')->hasAttribute('data-invalid'))->toBeTrue()
            ->and($html->one('//*[@data-part="field"]/label')->getAttribute('for'))->toBe('observacion')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="control"]//textarea')->getAttribute('id'))->toBe('observacion')
            ->and($html->one('//*[@data-part="field"]/*[@data-part="error"]')->getAttribute('id'))->toBe('observacion-error')
            ->and($html->text('//*[@data-part="error"]'))->toBe('Escribe una observación.');
    });

    it('renders the ryr/ui control and keeps caller attributes', function () {
        $html = Html::parse((string) $this->blade('<x-ui.textarea name="observacion" label="Observación" maxlength="500" placeholder="Qué dijo el cliente" />'));

        $textarea = $html->labelledControl('Observación');

        expect($textarea->getAttribute('class'))->toContain('ryr-input')
            ->and($textarea->getAttribute('rows'))->toBe('4')
            ->and($textarea->getAttribute('maxlength'))->toBe('500')
            ->and($textarea->getAttribute('placeholder'))->toBe('Qué dijo el cliente');
    });
});
