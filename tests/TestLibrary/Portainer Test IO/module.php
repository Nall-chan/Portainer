<?php

declare(strict_types=1);

/**
 * PortainerTestIO
 * Ersetzt den Portainer IO in den Unit-Tests: zeichnet die Anfragen der Kind-Instanzen auf
 * und beantwortet sie mit der im Test hinterlegten Antwort, ohne Netzwerkzugriff.
 */
class PortainerTestIO extends IPSModuleStrict
{
    /** @var array[] Empfangene Anfragen (Felder aus \Portainer\ForwardData) */
    public static array $Requests = [];
    /** @var array Antwort mit den Feldern aus \Portainer\IOResponse */
    public static array $Response = [];

    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        $this->SetStatus(IS_ACTIVE);
    }

    public function ForwardData(string $JSONString): string
    {
        self::$Requests[] = json_decode($JSONString, true);
        return serialize(self::$Response);
    }
}
