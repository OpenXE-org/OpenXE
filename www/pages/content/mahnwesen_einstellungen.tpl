<div id="tabs">
    <ul>
            <li><a href="#tabs-1">[TABTEXT1]</a></li>
    </ul>
    <div id="tabs-1">
        [MESSAGE]
        <form method="post" action="index.php?module=mahnwesen&amp;action=einstellungen">
            <input type="hidden" name="csrf_token" value="[CSRF_TOKEN]">
            <fieldset>
                <legend>{|Zahlungsfrist|}</legend>
                <label for="frist_letzte_stufe">{|Ersatzfrist letzte Mahnstufe (Tage)|}</label>
                <input type="number" id="frist_letzte_stufe" name="frist_letzte_stufe" min="1" step="1" value="[FRIST_LETZTE_STUFE]" required>
                <input type="submit" name="submit" value="Speichern">
            </fieldset>
        </form>
        [TAB1]
        [TAB1NEXT]
    </div>
</div>
